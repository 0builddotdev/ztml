package ztml

import (
	"errors"
	"io/fs"
	"strings"
	"unicode/utf8"
)

// Files and the order in which they are checked (SPEC §5.6).

// Options say what templates can use besides their data.
type Options struct {
	// Files holds the templates. The path 'ui/table' is the file ui/table.html.
	Files fs.FS
	// AppKeys are the keys that $app can have. Any other key is a compile error.
	AppKeys []string
	// Plugins are the start-tag attribute plugins (SPEC §9), run in order.
	Plugins []Plugin
	// Filters lists the host filters enabled at compile time (SPEC §10).
	// Allowed names are "url", "asset" and "t".
	Filters []string
}

// file is one compiled template file.
type file struct {
	path   string // "" for Compile
	src    string
	body   *block
	blocks map[string]*block // its fragments and snippets
	calls  []*call           // every data-zt-render, in the order of the source

	runsOn  bool // something follows it: a data-zt-render names this file, or it has a layout
	openEnd int  // a comment or < that the end of the file cuts off, or -1
}

// block returns the block with that name, or the whole file for "".
func (f *file) block(name string) *block {
	if name == "" {
		return f.body
	}
	return f.blocks[name]
}

func (f *file) errorAt(offset int, code, message string) *Error {
	err := errorAt(f.src, offset, code, message)
	err.File = f.path
	return err
}

// Compile parses a template that uses no other files and no $app.
func Compile(src string) (*Template, error) {
	return Options{}.compile("", src)
}

// Compile parses a template string using these options.
func (o Options) Compile(src string) (*Template, error) {
	return o.compile("", src)
}

// CompileFile parses the template with this path, such as "posts/index", and
// every file that it renders.
func (o Options) CompileFile(path string) (*Template, error) {
	src, found, err := o.read(path)
	if err != nil {
		return nil, err
	}
	if !found {
		return nil, errors.New("there is no template " + path)
	}
	return o.compile(path, src)
}

func (o Options) read(path string) (src string, found bool, err error) {
	if o.Files == nil {
		return "", false, nil
	}
	content, err := fs.ReadFile(o.Files, path+".html")
	if errors.Is(err, fs.ErrNotExist) {
		return "", false, nil
	}
	return string(content), err == nil, err
}

func (o Options) compile(path, src string) (*Template, error) {
	plugins, pluginOn, err := preparePlugins(o.Plugins)
	if err != nil {
		return nil, err
	}
	hostFilters, err := prepareHostFilters(o.Filters)
	if err != nil {
		return nil, err
	}
	appKeys := map[string]bool{}
	for _, key := range o.AppKeys {
		appKeys[key] = true
	}

	entry, err := compileFile(path, src, appKeys, plugins, pluginOn, hostFilters)
	if err != nil {
		return nil, err
	}
	files := map[string]*file{path: entry}
	order := []*file{entry}
	for i := 0; i < len(order); i++ { // order grows in the loop
		for _, c := range order[i].calls {
			if _, seen := files[c.path]; c.path != "" && !seen {
				src, found, err := o.read(c.path)
				if err != nil {
					return nil, err
				}
				if !found {
					files[c.path] = nil // link reports it
					continue
				}
				f, err := compileFile(c.path, src, appKeys, plugins, pluginOn, hostFilters)
				if err != nil {
					return nil, err
				}
				files[c.path] = f
				order = append(order, f)
			}
			if f := files[c.path]; c.path != "" && c.name == "" && f != nil {
				f.runsOn = true
			}
		}
	}
	for _, f := range order {
		if err := f.link(files); err != nil {
			return nil, err
		}
	}
	return &Template{entry: entry, plugins: plugins, hostFilters: hostFilters}, nil
}

// compileFile compiles one file without looking at any other. It first splits
// the source into tokens, and then compiles them from left to right until the
// first error.
func compileFile(path, src string, appKeys map[string]bool, plugins []compiledPlugin, pluginOn map[string]bool, hostFilters map[string]bool) (*file, error) {
	src = strings.TrimPrefix(src, "\ufeff") // some editors write a byte order mark (SPEC §6)
	if valid := validUTF8(src); valid < len(src) {
		err := errorAt(src, valid, SyntaxError, "this file isn't valid UTF-8")
		err.File = path
		return nil, err
	}
	f := &file{path: path, src: src, blocks: map[string]*block{}, openEnd: -1}
	f.body = &block{file: f}
	c := &compiler{src: src, file: f, owner: f.body, appKeys: appKeys, plugins: plugins, pluginOn: pluginOn, hostFilters: hostFilters}
	scanErr := (&scanner{compiler: c, openNames: map[string]int{}}).scan()
	err := c.block(0, len(c.tokens))
	if err == nil {
		err = scanErr
	} else if scanErr != nil {
		if zerr, ok := err.(*Error); ok && scanErr.(*Error).offset < zerr.offset {
			err = scanErr
		}
	}
	if err != nil {
		if zerr, ok := err.(*Error); ok {
			zerr.File = path
		}
		return nil, err
	}
	c.copyTo(len(src))
	f.body.nodes = c.nodes
	if c.layout != nil {
		c.layout.call.setContent(c.nodes)
		f.body.nodes = append(c.prelude, node{call: c.layout.call})
		f.runsOn = true
	}
	f.openEnd = c.openEnd()
	return f, nil
}

// validUTF8 returns the length of the part of src that is valid UTF-8.
func validUTF8(src string) int {
	pos := 0
	for pos < len(src) {
		ch, size := utf8.DecodeRuneInString(src[pos:])
		if ch == utf8.RuneError && size == 1 {
			break
		}
		pos += size
	}
	return pos
}

// openEnd returns where a comment starts that has no end, or a < that is the
// last character. Both would change what follows the file.
func (c *compiler) openEnd() int {
	if len(c.tokens) == 0 {
		return -1
	}
	last := c.tokens[len(c.tokens)-1]
	if last.kind == textToken && strings.HasSuffix(c.src, "<") {
		return len(c.src) - 1
	}
	if strings.HasPrefix(c.src[last.start:], "<!--") {
		if bodyEnd, _ := commentEnd(c.src, last.start+len("<!--")); bodyEnd < 0 {
			return last.start
		}
	}
	return -1
}
