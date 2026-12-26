package ztml

import (
	"slices"
	"strings"
)

// Start tags, and the directives that set attributes or content: data-zt-bind,
// data-zt-class and data-zt-html (SPEC §5.2).

const bindPrefix = "data-zt-bind:"

// startTag is the start tag of a directive element (or an element with plugins).
// It is put together when rendering, because the data decides which attributes are left.
type startTag struct {
	tagName    string // ASCII lowercase element name
	open       string // the < and the name
	attributes []tagAttribute
	rest       string // everything after the last attribute
	pluginIdx  []int  // render-time plugin indices, if any
}

// tagAttribute is one attribute as it was written. It isn't output if it has
// no before, bind, class or isLit.
type tagAttribute struct {
	gap   string // the whitespace and slashes before it
	name  string // as written, for bind, class and plugins
	lower string // ASCII lowercase name (empty for removed directives)

	// A static attribute is before + value + after. With class, only the value is
	// used.
	before, after string
	value         node
	hasValue      bool // false for boolean static attribute (no '=')

	// A compile-time plugin-rewritten literal attribute.
	isLit    bool
	litText  string
	litBare  bool
	litValue any

	bind         *operand
	allowComplex bool          // true if lower is in some registered plugin's on list
	kind         attributeKind // for bind
	class        *operand
}

// ---- Compiling

// attributes compiles the start tag of an element without directives.
func (c *compiler) attributes(t *tag) error {
	var indices []int
	var watched map[string]bool
	if len(c.plugins) > 0 {
		present := map[string]bool{}
		for _, a := range t.attributes {
			present[a.name] = true
		}
		indices, watched = relevantPlugins(present, c.plugins)
	}

	values := make([]node, len(t.attributes))
	hasVal := make([]bool, len(t.attributes))
	seenOn := map[string]bool{}
	for i, a := range t.attributes {
		if err := c.checkName(a); err != nil {
			return err
		}
		if c.pluginOn[a.name] {
			if seenOn[a.name] {
				return c.fail(a.start, InvalidDirective, a.name+" is already on this element")
			}
			seenOn[a.name] = true
		}
		checkRefs := watched[a.name] && !a.broken
		if a.valueStart == a.valueEnd || (!checkRefs && !t.inNoscript && c.nextInterpolation(a.valueStart, a.valueEnd) < 0) {
			continue
		}
		value, err := c.attributeValue(t, a, checkRefs)
		if err != nil {
			return err
		}
		values[i] = value
		hasVal[i] = true
	}

	if len(indices) == 0 {
		// No plugins apply: original fast path.
		for i, a := range t.attributes {
			if !hasVal[i] {
				continue
			}
			c.copyTo(a.valueStart)
			c.nodes = append(c.nodes, values[i])
			c.pos = a.valueEnd
		}
		return nil
	}

	st := &startTag{tagName: t.name, open: c.src[t.start:t.nameEnd]}
	end := t.nameEnd
	dynamicWatched := false
	anyDynamic := false
	for i, a := range t.attributes {
		compiled := tagAttribute{
			gap:   c.src[end:a.start],
			name:  c.src[a.start:a.nameEnd],
			lower: a.name,
		}
		end = a.end
		if a.equals < 0 || a.broken {
			compiled.before = c.src[a.start:a.end]
		} else {
			compiled.hasValue = true
			compiled.before = c.src[a.start:a.valueStart]
			compiled.after = c.src[a.valueEnd:a.end]
			if hasVal[i] {
				compiled.value = values[i]
				if hasExpr(values[i]) {
					anyDynamic = true
					if watched[a.name] {
						dynamicWatched = true
					}
				}
			} else {
				compiled.value = node{parts: []node{{text: c.src[a.valueStart:a.valueEnd]}}}
			}
		}
		st.attributes = append(st.attributes, compiled)
	}
	st.rest = c.src[end:t.end]

	c.copyTo(t.start)
	c.hasOutput = true
	if !dynamicWatched {
		rewritten, err := compileStaticPlugins(st.tagName, st.attributes, c.plugins, indices, watched)
		if err != nil {
			return err
		}
		st.attributes = rewritten
		if !anyDynamic {
			// Fully static tag: emit literal HTML directly.
			in := make([]renderedAttr, len(st.attributes))
			for i, a := range st.attributes {
				ra := renderedAttr{gap: a.gap}
				if a.isLit {
					ra.text, ra.bare = a.litText, a.litBare
				} else if a.before == "" {
					ra.omitted = true
				} else if !a.hasValue {
					ra.text, ra.bare = a.before, true
				} else {
					ra.text = a.before + rawAttrText(a.value) + a.after
				}
				in[i] = ra
			}
			var out strings.Builder
			renderTagSlice(&out, st.open, in, st.rest)
			c.nodes = append(c.nodes, node{text: out.String()})
			c.pos = t.end
			return nil
		}
	} else {
		st.pluginIdx = indices
	}
	c.nodes = append(c.nodes, node{tag: st})
	c.pos = t.end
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
	result := &startTag{tagName: e.name, open: c.src[e.start:e.nameEnd]}
	end := e.nameEnd
	classAt := -1 // the attribute that the classes are output in
	var preWatched map[string]bool
	if len(c.plugins) > 0 && e.name != "template" {
		present := map[string]bool{}
		for _, a := range e.attributes {
			if target, isBind := strings.CutPrefix(a.name, bindPrefix); isBind && target != "" {
				present[asciiLower(target)] = true
			} else if a.name == "data-zt-class" {
				present["class"] = true
			} else if !a.isDirective() {
				present[a.name] = true
			}
		}
		_, preWatched = relevantPlugins(present, c.plugins)
	}
	seenOn := map[string]bool{}
	for i, a := range e.attributes {
		compiled := tagAttribute{gap: c.src[end:a.start]}
		end = a.end
		if a.isDirective() {
			problem := e.conflict(i, d)
			if problem == "" && movesMarkup(a.name) && (e.inNoscript || e.name == "noscript" || e.isGraphic()) {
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
				target := c.src[a.start+len(bindPrefix) : a.nameEnd]
				lower := asciiLower(target)
				compiled.name = target
				compiled.lower = lower
				compiled.bind = d.bind
				compiled.allowComplex = c.pluginOn[lower]
				compiled.kind = kindOf(e.name, a.name[len(bindPrefix):])
			} else if a.name == "data-zt-class" && classAt < 0 {
				compiled.name = "class"
				compiled.lower = "class"
				classAt = i
			}
		} else {
			if err := c.checkName(a); err != nil {
				return nil, err
			}
			if e.name == "template" {
				return nil, c.fail(a.start, SyntaxError, "a <template> with directives can't have other attributes")
			}
			if c.pluginOn[a.name] {
				if seenOn[a.name] {
					return nil, c.fail(a.start, InvalidDirective, a.name+" is already on this element")
				}
				seenOn[a.name] = true
			}
			value, err := c.attributeValue(e.tag, a, preWatched[a.name] && !a.broken)
			if err != nil {
				return nil, err
			}
			compiled.name = c.src[a.start:a.nameEnd]
			compiled.lower = a.name
			compiled.value = value
			if a.equals < 0 || a.broken { // it has no value
				compiled.before = c.src[a.start:a.end]
			} else {
				compiled.hasValue = true
				compiled.before, compiled.after = c.src[a.start:a.valueStart], c.src[a.valueEnd:a.end]
			}
			if a.name == "class" {
				if classAt < 0 {
					classAt = i
				} else if result.attributes[classAt].before == "" {
					result.attributes[classAt].name = ""
					result.attributes[classAt].lower = ""
					classAt = i
				}
			}
		}
		result.attributes = append(result.attributes, compiled)
	}
	if d.class != nil {
		result.attributes[classAt].class = d.class
	}
	result.rest = c.src[end:e.end]

	if len(c.plugins) > 0 && e.name != "template" {
		present := map[string]bool{}
		for _, a := range result.attributes {
			if a.lower != "" {
				present[a.lower] = true
			}
		}
		indices, watched := relevantPlugins(present, c.plugins)
		if len(indices) > 0 {
			dynamicWatched := false
			for _, a := range result.attributes {
				if a.lower == "" || !watched[a.lower] {
					continue
				}
				if a.bind != nil || a.class != nil || (a.hasValue && hasExpr(a.value)) {
					dynamicWatched = true
					break
				}
			}
			if !dynamicWatched {
				rewritten, err := compileStaticPlugins(result.tagName, result.attributes, c.plugins, indices, watched)
				if err != nil {
					return nil, err
				}
				result.attributes = rewritten
			} else {
				result.pluginIdx = indices
			}
		}
	}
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
	// scan has also reported an end tag with a mistake in it.
	if pos := c.skip(e.end, htmlSpace); pos < end && !c.isEndTag(pos, e.name) {
		return 0, c.fail(pos, SyntaxError, "an element with "+directive+" has to be empty")
	}
	return end, nil
}

// ---- Rendering

func (r *renderer) startTag(t *startTag) error {
	if len(t.pluginIdx) == 0 {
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

	attrs := make([]renderedAttr, len(t.attributes))
	for i, a := range t.attributes {
		ra, err := r.evalTagAttribute(a)
		if err != nil {
			return err
		}
		attrs[i] = ra
	}
	attrs, err := applyPlugins(t.tagName, attrs, r.plugins, t.pluginIdx)
	if err != nil {
		return err
	}
	for _, a := range attrs {
		if a.omitted {
			continue
		}
		switch a.value.(type) {
		case []any, *Map:
			return r.fail(a.bindOffset, TypeError, "a list or map can't be an attribute value, except with | json")
		}
	}
	renderTagSlice(r.out, t.open, attrs, t.rest)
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
	case a.isLit:
		return a.litText, a.litBare, nil
	case a.class != nil:
		text, _, err = r.class(a)
		return text, false, err
	case a.bind != nil:
		text, bare, _, err = r.bind(a)
		return text, bare, err
	case a.before == "":
		return "", false, nil
	}
	value, err := r.attribute(a.value)
	return a.before + value + a.after, false, err
}

func (r *renderer) evalTagAttribute(a tagAttribute) (renderedAttr, error) {
	ra := renderedAttr{gap: a.gap, name: a.name, lower: a.lower, origIndex: -1}
	switch {
	case a.isLit:
		ra.text = a.litText
		ra.bare = a.litBare
		ra.value = a.litValue
		return ra, nil
	case a.class != nil:
		text, joined, err := r.class(a)
		if err != nil {
			return ra, err
		}
		if text == "" {
			ra.omitted = true
			return ra, nil
		}
		ra.text = text
		ra.value = decode(joined, 0, len(joined)).src
		return ra, nil
	case a.bind != nil:
		text, bare, val, err := r.bind(a)
		if err != nil {
			return ra, err
		}
		if text == "" && val == nil {
			ra.omitted = true
			return ra, nil
		}
		ra.text = text
		ra.bare = bare
		ra.value = val
		ra.bindOffset = a.bind.offset
		return ra, nil
	case a.before == "":
		ra.omitted = true
		return ra, nil
	}
	if !a.hasValue {
		ra.text = a.before
		ra.bare = true
		ra.value = true
		return ra, nil
	}
	val, err := r.attribute(a.value)
	if err != nil {
		return ra, err
	}
	ra.text = a.before + val + a.after
	ra.value = decode(val, 0, len(val)).src
	return ra, nil
}

func (r *renderer) bind(a tagAttribute) (text string, bare bool, pluginVal any, err error) {
	value, err := a.bind.expr.eval(r)
	if err != nil || value == nil || value == false {
		return "", false, nil, err
	}
	if value == true {
		return a.name, true, true, nil
	}
	text, ok := toText(value)
	if !ok {
		if a.allowComplex {
			return "", false, value, nil
		}
		return "", false, nil, r.fail(a.bind.offset, TypeError, "a list or map can't be an attribute value, except with | json")
	}
	if a.kind == urlAttribute {
		text = safeURL(text)
	}
	return a.name + `="` + htmlEscaper.Replace(text) + `"`, false, text, nil
}

// class adds the classes of a data-zt-class to those of the static attribute.
func (r *renderer) class(a tagAttribute) (string, string, error) {
	static, err := r.attribute(a.value)
	if err != nil {
		return "", "", err
	}
	value, err := a.class.expr.eval(r)
	if err != nil {
		return "", "", err
	}
	classes, ok := value.(*Map)
	if !ok && value != nil {
		return "", "", r.fail(a.class.offset, TypeError, "data-zt-class needs a map, such as { active: true }")
	}

	var tokens []string
	seen := map[string]bool{}
	add := func(text string) {
		for _, token := range strings.FieldsFunc(text, func(ch rune) bool { return strings.ContainsRune(htmlSpace, ch) }) {
			if !seen[token] {
				seen[token] = true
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
		return "", "", nil
	}
	joined := strings.Join(tokens, " ")
	return a.name + `="` + joined + `"`, joined, nil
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
