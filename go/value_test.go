package ztml

import (
	"slices"
	"testing"
)

// The conformance suite can't check these yet: order needs loops, and `+` and
// quotes in output need SPEC §8.

func TestDecodeJSONKeepsKeyOrder(t *testing.T) {
	m, err := DecodeJSON([]byte(`{"b": 1, "10": 2, "a": 3, "2": 4}`))
	if err != nil {
		t.Fatal(err)
	}
	if want := []string{"b", "10", "a", "2"}; !slices.Equal(m.Keys(), want) {
		t.Errorf("got %v, want %v", m.Keys(), want)
	}
}

func TestDecodeJSONRejects(t *testing.T) {
	for _, src := range []string{``, `[1]`, `{"a": 1e999}`, `{"a": 1} x`, `{"a": [1}`,
		`{"a": "\ud800"}`, `{"a": "\udc4d"}`, `{"a": "\ud83dx"}`, `{"\ud83d\ud83d": 1}`, "{\"a\": \"\xff\"}"} {
		if _, err := DecodeJSON([]byte(src)); err == nil {
			t.Errorf("%s was accepted", src)
		}
	}
}

func TestFormatNumberExponents(t *testing.T) {
	for want, f := range map[string]float64{
		"1e+21": 1e21, "-1.5e+300": -1.5e300, "5e-324": 5e-324,
		"1.25e-7": 1.25e-7, "999999999999999900000": 999999999999999900000,
	} {
		if got := formatNumber(f); got != want {
			t.Errorf("got %s, want %s", got, want)
		}
	}
}

func TestOutputIsEscaped(t *testing.T) {
	data := NewMap()
	data.Set("x", `<script>alert("1")</script>`)
	got, err := compileAndRender("<!-- @props x -->{{ x }}", data, Strict)
	if err != nil || got.HTML != "&lt;script&gt;alert(&#34;1&#34;)&lt;/script&gt;" {
		t.Errorf("got %q, %v", got, err)
	}
}

func TestDecodeJSONAcceptsSurrogatePairs(t *testing.T) {
	m, err := DecodeJSON([]byte(`{"a": "\ud83d\udc4d", "b": "\\ud800"}`))
	if err != nil {
		t.Fatal(err)
	}
	if a, _ := m.Get("a"); a != "\U0001F44D" {
		t.Errorf("got %q", a)
	}
	if b, _ := m.Get("b"); b != `\ud800` {
		t.Errorf("got %q", b)
	}
}
