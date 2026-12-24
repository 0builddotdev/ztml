package ztml

import (
	"fmt"
	"strings"
	"testing"
	"time"
)

// These took seconds or minutes when the time grew with the square of the input.
// Now each takes less than 0.2 seconds, so the limit also holds on a slow computer.
func TestTimeIsLinear(t *testing.T) {
	long := strings.Repeat("a", 1_000_000)
	maps := make([]map[string]int, 50_000)
	classes := map[string]bool{}
	for i := range maps {
		maps[i] = map[string]int{"id": i}
		classes[fmt.Sprint("c", i)] = true
	}
	for name, test := range map[string]struct {
		src   string
		value any
	}{
		"attribute":  {`<input value="{{ x }}">`, long},
		"url":        {`<a href="{{ x }}"></a>`, long},
		"bound url":  {`<a data-zt-bind:href="x"></a>`, long},
		"uniq":       {`{{ x | uniq | size }}`, maps},
		"class":      {`<p data-zt-class="x"></p>`, classes},
		"references": {strings.Repeat("{{ x }}&amp;", 10_000), 1},
		"one line":   {strings.Repeat(`<b data-zt-if="x">x</b>`, 40_000), 1},
		"end tags":   {strings.Repeat("<b>", 50_000) + strings.Repeat("</i>", 50_000), 1},
	} {
		t.Run(name, func(t *testing.T) {
			start := time.Now()
			tmpl, err := Compile("<!-- @props x -->" + test.src)
			if err != nil {
				t.Fatal(err)
			}
			if _, err := tmpl.Render(map[string]any{"x": test.value}, nil, Strict); err != nil {
				t.Fatal(err)
			}
			if took := time.Since(start); took > 3*time.Second {
				t.Errorf("took %v", took)
			}
		})
	}
}

// The end of {{ }} is looked for in growing pieces of the text after it. Wherever
// such a piece ends, the result has to be the same.
func TestLongInterpolation(t *testing.T) {
	for spaces := range 220 {
		src := "{{ " + strings.Repeat(" ", spaces) + `"&#65;}}\"&#x7d;&amp;" | append: &quot;b&quot; &#125;}&amp;{{ 1 }}`
		if got, err := compileAndRender(src, nil, Strict); err != nil || got.HTML != "A}}&#34;}&amp;b&amp;1" {
			t.Fatalf("got %q, %v with %d spaces", got.HTML, err, spaces)
		}
	}
}
