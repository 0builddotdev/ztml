package ztml

import (
	"slices"
	"strings"
)

// Start tags, and the directives that set attributes or content: data-zt-bind,
// data-zt-class and data-zt-html (SPEC §5.2).

const bindPrefix = "data-zt-bind:"

// startTag is the start tag of a directive element. It is put together when
// rendering, because the data decides which attributes are left.
type startTag struct {
	open       string // the < and the name
	attributes []tagAttribute
	rest       string // everything after the last attribute
}

// tagAttribute is one attribute as it was written. It isn't output if it has
// no before, bind or class.
type tagAttribute struct {
	gap  string // the whitespace and slashes before it
	name string // as written, for bind and class

	// A static attribute is before + value + after. With class, only the value is
	// used.
	before, after string
	value         node

	bind  *operand
	kind  attributeKind // for bind
	class *operand
}

// ---- Compiling

// attributes compiles the start tag of an element without directives.
func (c *compiler) attributes(t token) error {
	for _, a := range t.tag.attributes {
		if err := c.checkName(a); err != nil {
			return err
		}
		if c.nextInterpolation(a.valueStart, a.valueEnd) < 0 {
			if t.noscript {
				if err := c.checkNoscript(a.valueStart, a.valueEnd, nil); err != nil {
					return err
				}
			}
			continue
		}
		c.copyTo(a.valueStart)
		value, err := c.attributeValue(t.tag.name, a)
		if t.noscript {
			err = c.checkNoscript(a.valueStart, a.valueEnd, err)
		}
		if err != nil {
			return err
		}
		c.nodes = append(c.nodes, value)
		c.pos = a.valueEnd
	}
	return nil
}

func (c *compiler) checkName(a attribute) error {
	if strings.HasPrefix(a.name, "data-zt-") {
		return c.fail(a.start, UnknownDirective, "there is no directive "+a.name)
	}
	return nil
}

// startTag compiles the start tag of a directive element.
func (c *compiler) startTag(e element, d *directives) (*startTag, error) {
	result := &startTag{open: c.src[e.start:e.nameEnd]}
	end := e.nameEnd
	classAt := -1 // the attribute that the classes are output in
	for i, a := range e.attributes {
		compiled := tagAttribute{gap: c.src[end:a.start]}
		end = a.end
		if a.isDirective() {
			problem := e.conflict(i, d)
			if start := c.tokens[e.first]; problem == "" && isStacking(a.name) && (start.noscript || e.inForeign) {
				problem = a.name + " can't be used in <noscript>, <svg> or <math>, because browsers read the markup there differently"
			}
			if problem == "" && a.isJSON() && !c.isJSONScript(e.tag) {
				problem = a.name + ` needs a <script> with a type such as "application/json"`
			}
			if problem != "" {
				return nil, c.fail(a.start, InvalidDirective, problem)
			}
			if err := c.directive(a, d); err != nil {
				return nil, err
			}
			if strings.HasPrefix(a.name, bindPrefix) {
				compiled.name = c.src[a.start+len(bindPrefix) : a.nameEnd]
				compiled.bind = d.bind
				compiled.kind = kindOf(e.name, a.name[len(bindPrefix):])
			} else if a.name == "data-zt-class" && classAt < 0 {
				compiled.name = "class"
				classAt = i
			}
		} else {
			if err := c.checkName(a); err != nil {
				return nil, err
			}
			if e.name == "template" {
				return nil, c.fail(a.start, SyntaxError, "a <template> with directives can't have other attributes")
			}
			value, err := c.attributeValue(e.name, a)
			if c.tokens[e.first].noscript {
				err = c.checkNoscript(a.valueStart, a.valueEnd, err)
			}
			if err != nil {
				return nil, err
			}
			compiled.value = value
			if a.valueStart == 0 { // it has no value
				compiled.before = c.src[a.start:a.end]
			} else {
				compiled.before, compiled.after = c.src[a.start:a.valueStart], c.src[a.valueEnd:a.end]
			}
			if a.name == "class" {
				compiled.name = c.src[a.start:a.nameEnd]
				if classAt >= 0 {
					result.attributes[classAt].name = ""
				}
				classAt = i
			}
		}
		result.attributes = append(result.attributes, compiled)
	}
	if d.class != nil {
		result.attributes[classAt].class = d.class
	}
	result.rest = c.src[end:e.end]
	return result, nil
}

// conflict returns why the directive at attributes[i] can't be used with the
// rest of its tag, or "".
func (e element) conflict(i int, d *directives) string {
	a := e.attributes[i]
	has := func(attributes []attribute, name string) bool {
		return slices.ContainsFunc(attributes, func(other attribute) bool { return other.name == name })
	}
	before := e.attributes[:i]
	for _, other := range before {
		if other.isDirective() && other.name != a.name && (excludes(a.name, other) || excludes(other.name, a)) {
			return a.name + " can't be on the same element as " + other.name
		}
	}
	switch target, isBind := strings.CutPrefix(a.name, bindPrefix); {
	case a.isControlFlow():
		if has(before, "data-zt-snippet") || has(before, "data-zt-fill") {
			return "this element isn't output here, so " + a.name + " can't be used on it"
		}
		if !d.allows(a.name) {
			return a.name + " can't be used here"
		}
		return ""
	case has(before, a.name):
		return a.name + " is already on this element"
	case a.name == "data-zt-fragment":
		if has(before, "data-zt-snippet") || has(before, "data-zt-fill") {
			return "an element can be only one of fragment, snippet and fill"
		}
	case a.name == "data-zt-snippet" || a.name == "data-zt-fill":
		if a.name == "data-zt-fill" && !d.canFill {
			return "data-zt-fill has to be directly inside a data-zt-render or a file with @layout"
		}
		if has(before, "data-zt-fragment") || has(before, "data-zt-snippet") || has(before, "data-zt-fill") || len(d.seen) > 0 {
			return "this element isn't output here, so it can't have conditions, loops or another block"
		}
	case a.name == "data-zt-html" || a.name == "data-zt-render" || a.name == "data-zt-slot":
		if has(before, "data-zt-html") || has(before, "data-zt-render") || has(before, "data-zt-slot") {
			return "use only one of data-zt-html, data-zt-render and data-zt-slot"
		}
		isSpecial := rawElements[e.name] != nil || textElements[e.name] != nil
		if voidElements[e.name] || e.endTag == e.first || isSpecial {
			return "this element can't have other HTML content"
		}
	case a.name == "data-zt-once":
		return ""
	case isStacking(a.name):
		if e.name != "template" {
			return a.name + " only works on a <template>"
		}
	case a.isJSON():
		if has(before, "data-zt-json") || has(before, "data-zt-json-merge") {
			return "use either data-zt-json or data-zt-json-merge"
		}
	case e.name == "template":
		return "a <template> with directives isn't output, so it can't have attributes"
	case isBind:
		if target == "" || strings.HasPrefix(target, "data-zt-") {
			return "data-zt-bind: needs the name of an ordinary attribute"
		}
		switch kindOf(e.name, target) {
		case jsAttribute, styleAttribute, unsafeAttribute:
			return target + " can't be bound safely"
		}
		if has(e.attributes, target) {
			return "this element already has the attribute " + target
		}
		if target == "class" && has(before, "data-zt-class") {
			return "use either data-zt-class or data-zt-bind:class"
		}
	default: // data-zt-class
		if has(before, bindPrefix+"class") {
			return "use either data-zt-class or data-zt-bind:class"
		}
		first := slices.IndexFunc(e.attributes, func(other attribute) bool { return other.name == "class" })
		if first >= 0 && has(e.attributes[first+1:], "class") {
			return "this element has more than one class attribute"
		}
	}
	return ""
}

// rawHTML compiles the content of an element with data-zt-html.
func (c *compiler) rawHTML(e element, value operand) error {
	end, err := c.emptyContent(e, "data-zt-html")
	if err != nil {
		return err
	}
	c.nodes = append(c.nodes, node{expr: value.expr, offset: value.offset, raw: true})
	c.pos = end
	return nil
}

// emptyContent checks that there is only whitespace in e, and returns where its
// content ends.
func (c *compiler) emptyContent(e element, directive string) (int, error) {
	end := len(c.src) // if the end tag is missing, which scan has reported
	if e.endTag < len(c.tokens) {
		end = c.tokens[e.endTag].start
	}
	if pos := c.skip(e.end, htmlSpace); pos < end {
		return 0, c.fail(pos, SyntaxError, "an element with "+directive+" has to be empty")
	}
	return end, nil
}

// ---- Rendering

func (r *renderer) startTag(t *startTag) error {
	w := tagWriter{out: r.out}
	w.write(t.open)
	for _, a := range t.attributes {
		text, bare, err := r.tagAttribute(a)
		if err != nil {
			return err
		}
		if text == "" {
			w.skip(a.gap)
			continue
		}
		w.keep(a.gap + text)
		w.bare = bare
	}
	w.keep(t.rest)
	return nil
}

// tagWriter keeps the parts of a start tag apart when something between them is
// left out.
type tagWriter struct {
	out     *strings.Builder
	skipped bool   // the attributes just before this were left out
	gap     string // what stood before the first of those
	bare    bool   // the last attribute was bound to true, so it has no value
}

func (w *tagWriter) skip(gap string) {
	if !w.skipped {
		w.skipped, w.gap = true, gap
	}
}

// keep writes text, which starts directly after any skipped attributes.
func (w *tagWriter) keep(text string) {
	if w.skipped && !startsWith(text, htmlSpace+">") {
		text = w.gap + text
	}
	w.skipped = false
	if w.bare && !startsWith(text, htmlSpace+"/>") {
		text = " " + text
	}
	w.bare = false
	w.write(text)
}

func (w *tagWriter) write(text string) { w.out.WriteString(text) }

func startsWith(text, set string) bool {
	return text != "" && strings.IndexByte(set, text[0]) >= 0
}

// tagAttribute returns "" if the attribute isn't output. bare is true for a
// bound attribute without a value.
func (r *renderer) tagAttribute(a tagAttribute) (text string, bare bool, err error) {
	switch {
	case a.class != nil:
		text, err = r.class(a)
		return text, false, err
	case a.bind != nil:
		return r.bind(a)
	case a.before == "":
		return "", false, nil
	}
	value, err := r.attribute(a.value)
	return a.before + value + a.after, false, err
}

func (r *renderer) bind(a tagAttribute) (text string, bare bool, err error) {
	value, err := a.bind.expr.eval(r)
	if err != nil || value == nil || value == false {
		return "", false, err
	}
	if value == true {
		return a.name, true, nil
	}
	text, ok := toText(value)
	if !ok {
		return "", false, r.fail(a.bind.offset, TypeError, "a list or map can't be an attribute value, except with | json")
	}
	if a.kind == urlAttribute {
		text = safeURL(text)
	}
	return a.name + `="` + htmlEscaper.Replace(text) + `"`, false, nil
}

// class adds the classes of a data-zt-class to those of the static attribute.
func (r *renderer) class(a tagAttribute) (string, error) {
	static, err := r.attribute(a.value)
	if err != nil {
		return "", err
	}
	value, err := a.class.expr.eval(r)
	if err != nil {
		return "", err
	}
	classes, ok := value.(*Map)
	if !ok && value != nil {
		return "", r.fail(a.class.offset, TypeError, "data-zt-class needs a map, such as { active: true }")
	}

	var tokens []string
	add := func(text string) {
		for _, token := range strings.FieldsFunc(text, func(ch rune) bool { return strings.ContainsRune(htmlSpace, ch) }) {
			if !slices.Contains(tokens, token) {
				tokens = append(tokens, token)
			}
		}
	}
	// The output is in double quotes, but the template may have used others.
	add(strings.ReplaceAll(static, `"`, "&#34;"))
	if classes != nil {
		for _, key := range classes.keys {
			if truthy(classes.values[key]) {
				add(htmlEscaper.Replace(key))
			}
		}
	}
	if len(tokens) == 0 && a.before == "" {
		return "", nil
	}
	return a.name + `="` + strings.Join(tokens, " ") + `"`, nil
}

// rawHTML renders a data-zt-html.
func (r *renderer) rawHTML(n node) error {
	value, err := n.expr.eval(r)
	if err != nil {
		return err
	}
	html, ok := value.(string)
	if !ok && value != nil {
		return r.fail(n.offset, TypeError, "data-zt-html needs a string")
	}
	r.out.WriteString(html)
	return nil
}
