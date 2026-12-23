package ztml

import "slices"

// data-zt-json and data-zt-json-merge: server data in a <script> that holds JSON
// (SPEC §7.2).

// jsonTypes are the types of a <script> that browsers never run as JavaScript.
var jsonTypes = []string{"application/json", "application/ld+json", "importmap", "speculationrules"}

// jsonScript is the content of such a script.
type jsonScript struct {
	value operand
	merge bool
	body  *Map // for merge: the JSON in the template, which must not be modified
}

// isJSONScript returns whether t is a <script> with one of the jsonTypes.
func (c *compiler) isJSONScript(t *tag) bool {
	isType := func(a attribute) bool { return a.name == "type" }
	i := slices.IndexFunc(t.attributes, isType)
	if t.name != "script" || i < 0 || slices.ContainsFunc(t.attributes[i+1:], isType) {
		return false
	}
	a := t.attributes[i]
	return slices.Contains(jsonTypes, asciiLower(c.src[a.valueStart:a.valueEnd]))
}

// jsonScript compiles the content of a <script> with one of these directives.
func (c *compiler) jsonScript(e element, script *jsonScript) error {
	content := e.first + 1
	if content == len(c.tokens) {
		return nil // the end tag is missing, which scan has reported
	}
	t := c.tokens[content]
	var mistake *jsonError
	if script.merge {
		script.body, mistake = parseJSONObject(c.src[t.start:t.end], maxNesting)
	} else if pos := c.skip(t.start, htmlSpace); pos < t.end {
		mistake = &jsonError{pos - t.start, "a script with data-zt-json has to be empty"}
	}
	err := c.special(t)
	if mistake != nil && (err == nil || t.start+mistake.offset < err.(*Error).offset) {
		err = c.fail(t.start+mistake.offset, SyntaxError, mistake.message)
	}
	if err != nil {
		return err
	}
	c.nodes = append(c.nodes, node{json: script})
	c.pos = t.end
	return nil
}

func (r *renderer) jsonScript(script *jsonScript) error {
	value, err := script.value.expr.eval(r)
	if err != nil {
		return err
	}
	if script.merge {
		patch, ok := value.(*Map)
		if !ok && value != nil {
			return r.fail(script.value.offset, TypeError, "data-zt-json-merge needs a map")
		}
		value = mergeJSON(script.body, patch)
	}
	writeJSON(r.out, value)
	return nil
}

// mergeJSON returns target with the changes in patch (RFC 7396). A nil value in
// patch removes a key. Neither map is modified.
func mergeJSON(target, patch *Map) *Map {
	if patch == nil {
		return target
	}
	result := NewMap()
	for _, key := range target.keys {
		if change, changed := patch.Get(key); !changed || change != nil {
			result.Set(key, target.values[key])
		}
	}
	for _, key := range patch.keys {
		change := patch.values[key]
		if inner, ok := change.(*Map); ok {
			old, _ := target.values[key].(*Map)
			if old == nil {
				old = NewMap()
			}
			change = mergeJSON(old, inner)
		}
		if change != nil {
			result.Set(key, change)
		}
	}
	return result
}
