package ztml

import (
	"fmt"
	"slices"
	"strings"
	"unicode/utf8"
)

// Plugin rewrites attributes of HTML start tags (SPEC §9).
type Plugin struct {
	// On lists the trigger attribute names. A plugin runs on a start tag only
	// when at least one attribute in On is currently present.
	On []string
	// With lists additional attribute names the plugin may read and write.
	With []string
	// Run is a pure function that takes the ASCII-lowercase tag name and an
	// ordered Map of present attributes in On ∪ With, and returns the desired
	// Map of attributes in On ∪ With.
	Run func(tag string, attrs *Map) *Map
	// Version identifies the plugin's behavior for compile caches.
	Version string
}

type compiledPlugin struct {
	on      map[string]bool
	watched map[string]bool
	run     func(tag string, attrs *Map) *Map
}

func validatePluginAttrName(name string) (string, error) {
	if name == "" {
		return "", fmt.Errorf("ztml plugin: attribute name must not be empty")
	}
	if !utf8.ValidString(name) {
		return "", fmt.Errorf("ztml plugin: attribute name %q is not valid UTF-8", name)
	}
	if strings.ContainsAny(name, htmlSpace+`/>="'<`) {
		return "", fmt.Errorf("ztml plugin: invalid attribute name %q", name)
	}
	lower := asciiLower(name)
	if strings.HasPrefix(lower, "data-zt-") {
		return "", fmt.Errorf("ztml plugin: attribute name %q must not start with data-zt-", name)
	}
	return lower, nil
}

func preparePlugins(plugins []Plugin) ([]compiledPlugin, map[string]bool, error) {
	if len(plugins) == 0 {
		return nil, nil, nil
	}
	compiled := make([]compiledPlugin, 0, len(plugins))
	pluginOn := map[string]bool{}
	for i, p := range plugins {
		if len(p.On) == 0 {
			return nil, nil, fmt.Errorf("ztml plugin %d: on must not be empty", i)
		}
		if p.Run == nil {
			return nil, nil, fmt.Errorf("ztml plugin %d: run must not be nil", i)
		}
		cp := compiledPlugin{
			on:      map[string]bool{},
			watched: map[string]bool{},
			run:     p.Run,
		}
		for _, name := range p.On {
			lower, err := validatePluginAttrName(name)
			if err != nil {
				return nil, nil, err
			}
			cp.on[lower] = true
			cp.watched[lower] = true
			pluginOn[lower] = true
		}
		for _, name := range p.With {
			lower, err := validatePluginAttrName(name)
			if err != nil {
				return nil, nil, err
			}
			cp.watched[lower] = true
		}
		compiled = append(compiled, cp)
	}
	return compiled, pluginOn, nil
}

// relevantPlugins computes which plugins may run on a start tag (SPEC §9.5),
// returning their indices in registration order and the union of watched names.
func relevantPlugins(present map[string]bool, plugins []compiledPlugin) ([]int, map[string]bool) {
	if len(plugins) == 0 {
		return nil, nil
	}
	seen := map[string]bool{}
	for k := range present {
		seen[k] = true
	}
	var indices []int
	var watched map[string]bool
	for i, p := range plugins {
		triggered := false
		for name := range p.on {
			if seen[name] {
				triggered = true
				break
			}
		}
		if !triggered {
			continue
		}
		indices = append(indices, i)
		if watched == nil {
			watched = map[string]bool{}
		}
		for name := range p.watched {
			watched[name] = true
			seen[name] = true
		}
	}
	return indices, watched
}

// renderedAttr represents a single attribute slot during compile-time or
// render-time plugin execution and start-tag assembly.
type renderedAttr struct {
	gap     string // leading whitespace/slashes before this attribute
	name    string // written attribute name (ASCII case preserved)
	lower   string // ASCII-lowercase name
	omitted bool   // true if omitted (e.g. removed directive or falsy bind)
	text    string // full attribute text (name or name="...")
	bare    bool   // true if boolean attribute without =value

	// Fields used by plugin execution:
	value      any  // bool(true), string (decoded), []any, or *Map
	bindOffset int  // expression offset for data-zt-bind attributes
	changed    bool // true if a plugin modified this existing attribute
	fromPlugin bool // true if a plugin inserted this new attribute
	origIndex  int  // index in original tagAttribute slice (-1 for plugin-inserted)
}

// samePluginValue compares two plugin values by content (and key order for maps).
func samePluginValue(a, b any) bool {
	if a == nil || b == nil {
		return a == nil && b == nil
	}
	switch av := a.(type) {
	case bool:
		bv, ok := b.(bool)
		return ok && av == bv
	case float64:
		bv, ok := b.(float64)
		return ok && av == bv
	case string:
		bv, ok := b.(string)
		return ok && av == bv
	case []any:
		bv, ok := b.([]any)
		if !ok || len(av) != len(bv) {
			return false
		}
		for i := range av {
			if !samePluginValue(av[i], bv[i]) {
				return false
			}
		}
		return true
	case *Map:
		bv, ok := b.(*Map)
		if !ok || len(av.keys) != len(bv.keys) {
			return false
		}
		for i, k := range av.keys {
			if bv.keys[i] != k || !samePluginValue(av.values[k], bv.values[k]) {
				return false
			}
		}
		return true
	}
	return false
}

// applyPlugins runs the selected plugins in order on attrs (SPEC §9.2–§9.4).
func applyPlugins(tagName string, attrs []renderedAttr, plugins []compiledPlugin, indices []int) ([]renderedAttr, error) {
	for _, idx := range indices {
		p := plugins[idx]

		// Map each watched lowercase name to its first present occurrence in attrs.
		firstPos := map[string]int{}
		anchor := -1
		input := NewMap()
		for i, a := range attrs {
			if a.omitted || a.lower == "" {
				continue
			}
			if !p.watched[a.lower] {
				continue
			}
			if _, exists := firstPos[a.lower]; exists {
				continue // duplicate static attr: only first is visible to plugins
			}
			firstPos[a.lower] = i
			if anchor < 0 && p.on[a.lower] {
				anchor = i
			}
			input.Set(a.lower, a.value)
		}
		if anchor < 0 {
			continue // not triggered after earlier plugins ran
		}

		out := p.run(tagName, input)
		if out == nil {
			out = NewMap()
		}

		// Validate output keys and values; normalize keys to ASCII lowercase.
		normalized := NewMap()
		for _, key := range out.keys {
			lower := asciiLower(key)
			if !p.watched[lower] {
				return nil, fmt.Errorf("ztml plugin returned undeclared attribute %q", key)
			}
			val := out.values[key]
			switch val.(type) {
			case nil, bool, string:
			case []any, *Map:
				pos, existed := firstPos[lower]
				if !existed || !samePluginValue(attrs[pos].value, val) {
					return nil, fmt.Errorf("ztml plugin returned invalid value type %T for attribute %q", val, key)
				}
			default:
				return nil, fmt.Errorf("ztml plugin returned invalid value type %T for attribute %q", val, key)
			}
			normalized.Set(lower, val)
		}

		// Track which existing watched attributes stay and collect new attributes.
		anchorRemoved := false
		for lower, pos := range firstPos {
			a := &attrs[pos]
			newVal, present := normalized.Get(lower)
			if !present || newVal == nil || newVal == false {
				a.omitted = true
				a.text = ""
				a.bare = false
				if pos == anchor {
					anchorRemoved = true
				}
				// Removing the first occurrence also removes later duplicates (SPEC §9.2).
				for j := pos + 1; j < len(attrs); j++ {
					if !attrs[j].omitted && attrs[j].lower == lower {
						attrs[j].omitted = true
						attrs[j].text = ""
						attrs[j].bare = false
					}
				}
				continue
			}
			if samePluginValue(a.value, newVal) {
				// Unchanged: keep verbatim original text/name/quotes.
				continue
			}
			a.value = newVal
			a.changed = true
			if newVal == true {
				a.text = a.name
				a.bare = true
			} else {
				s := newVal.(string)
				a.text = a.name + `="` + htmlEscaper.Replace(s) + `"`
				a.bare = false
			}
		}

		var additions []renderedAttr
		for _, lower := range normalized.keys {
			if _, existed := firstPos[lower]; existed {
				continue
			}
			val := normalized.values[lower]
			if val == nil || val == false {
				continue
			}
			ra := renderedAttr{
				gap:        " ",
				name:       lower,
				lower:      lower,
				value:      val,
				fromPlugin: true,
				origIndex:  -1,
			}
			if val == true {
				ra.text = lower
				ra.bare = true
			} else {
				s := val.(string)
				ra.text = lower + `="` + htmlEscaper.Replace(s) + `"`
				ra.bare = false
			}
			additions = append(additions, ra)
		}

		if len(additions) > 0 {
			if anchorRemoved {
				// First new attribute inherits the removed anchor's slot & leading gap.
				additions[0].gap = attrs[anchor].gap
				next := make([]renderedAttr, 0, len(attrs)-1+len(additions))
				next = append(next, attrs[:anchor]...)
				next = append(next, additions...)
				next = append(next, attrs[anchor+1:]...)
				attrs = next
			} else {
				// Anchor is kept: insert all new attributes right after it with " ".
				next := make([]renderedAttr, 0, len(attrs)+len(additions))
				next = append(next, attrs[:anchor+1]...)
				next = append(next, additions...)
				next = append(next, attrs[anchor+1:]...)
				attrs = next
			}
		}
	}
	return attrs, nil
}

// renderTagSlice writes open + attrs + rest using exact §5.2 gap-stripping and
// boolean-attribute spacing rules.
func renderTagSlice(out *strings.Builder, open string, attrs []renderedAttr, rest string) {
	w := tagWriter{out: out}
	w.write(open)
	for _, a := range attrs {
		if a.omitted || a.text == "" {
			w.skip(a.gap)
			continue
		}
		w.keep(a.gap + a.text)
		w.bare = a.bare
	}
	w.keep(rest)
}

// hasExpr reports whether any part of a compiled attribute value node is dynamic.
func hasExpr(n node) bool {
	return slices.ContainsFunc(n.parts, func(p node) bool { return p.expr != nil })
}

// rawAttrText returns the raw (un-decoded) text of a literal attribute value node.
func rawAttrText(n node) string {
	var b strings.Builder
	for _, p := range n.parts {
		b.WriteString(p.text)
	}
	return b.String()
}

// compileStaticPlugins runs relevant plugins at compile time on static
// attributes while leaving unwatched (possibly dynamic/directive) attributes
// untouched in place.
func compileStaticPlugins(tagName string, attrs []tagAttribute, plugins []compiledPlugin, indices []int, watched map[string]bool) ([]tagAttribute, error) {
	in := make([]renderedAttr, len(attrs))
	for i, a := range attrs {
		ra := renderedAttr{
			gap:       a.gap,
			name:      a.name,
			lower:     a.lower,
			origIndex: i,
		}
		if a.before == "" && a.bind == nil && a.class == nil && !a.isLit {
			ra.omitted = true
		} else if watched[a.lower] {
			if a.isLit {
				ra.text = a.litText
				ra.bare = a.litBare
				ra.value = a.litValue
			} else if !a.hasValue {
				ra.text = a.before
				ra.bare = true
				ra.value = true
			} else {
				raw := rawAttrText(a.value)
				ra.text = a.before + raw + a.after
				ra.value = decode(raw, 0, len(raw)).src
			}
		} else {
			// Unwatched attribute: keep slot intact (invisible to plugins).
			ra.text = "\x00"
		}
		in[i] = ra
	}

	out, err := applyPlugins(tagName, in, plugins, indices)
	if err != nil {
		return nil, err
	}

	result := make([]tagAttribute, len(out))
	for i, ra := range out {
		if ra.omitted {
			result[i] = tagAttribute{gap: ra.gap}
		} else if ra.fromPlugin {
			result[i] = tagAttribute{
				gap:      ra.gap,
				name:     ra.name,
				lower:    ra.lower,
				isLit:    true,
				litText:  ra.text,
				litBare:  ra.bare,
				litValue: ra.value,
			}
		} else if ra.changed {
			result[i] = tagAttribute{
				gap:      ra.gap,
				name:     ra.name,
				lower:    ra.lower,
				isLit:    true,
				litText:  ra.text,
				litBare:  ra.bare,
				litValue: ra.value,
			}
		} else {
			result[i] = attrs[ra.origIndex]
		}
	}
	return result, nil
}
