package ztml

import (
	"encoding"
	"encoding/json"
	"errors"
	"math"
	"math/big"
	"strings"
	"sync"
	"testing"
	"time"
)

type status string

type base struct {
	ID    int `json:"id"`
	Title string
}

type author struct {
	Name   string `json:"name,omitempty"`
	Posts  []*post
	secret string
}

type post struct {
	base
	*author
	Title   string    `zt:"title" json:"headline"`
	State   status    `json:"state"`
	Tags    []string  `json:"tags"`
	At      time.Time `json:"at"`
	Edited  *time.Time
	Hidden  string `json:"-"`
	Dash    int    `json:"-,"`
	Price   float32
	Any     any
	private int
}

type pointerText struct{ s string }

func (p *pointerText) MarshalText() ([]byte, error) { return []byte("<" + p.s + ">"), nil }

type hidden struct{ s string }

type box struct{ Child any }

type event struct {
	Title string
	*time.Time
}

type day struct{ time.Time }

type small uint8

// override embeds a type with MarshalText, but has its own.
type override struct {
	pointerText
	Name string
}

func (o override) MarshalText() ([]byte, error) { return []byte(o.Name), nil }

// delegating has its own MarshalJSON, but the result is that of the embedded type.
type delegating struct {
	ownJSON
	Cached int
}

func (d delegating) MarshalJSON() ([]byte, error) { return d.ownJSON.MarshalJSON() }

type delegatingPointer struct {
	pointerText
	Cached int
}

func (d *delegatingPointer) MarshalText() ([]byte, error) { return d.pointerText.MarshalText() }

type generic[T any] struct {
	ownJSON
	Cached T
}

func (g generic[T]) MarshalJSON() ([]byte, error) { return g.ownJSON.MarshalJSON() }

type borrowing struct {
	delegating
	X int
}

type borrowingPointer struct {
	*delegatingPointer
	X int
}

type panicking struct{}

func (panicking) MarshalJSON() ([]byte, error) { panic("oh no") }

type ownJSON struct{ fail bool }

func (o ownJSON) MarshalJSON() ([]byte, error) {
	if o.fail {
		return nil, errors.New("no luck")
	}
	return []byte(`{"z": 1, "a": [null]}`), nil
}

func bound(t *testing.T, value any) (string, error) {
	t.Helper()
	tmpl, err := Compile(`<!-- @props v --><template data-zt-html="v | json"></template>`)
	if err != nil {
		t.Fatal(err)
	}
	got, err := tmpl.Render(map[string]any{"v": value}, nil, Strict)
	return got.HTML, err
}

func TestBind(t *testing.T) {
	at := time.Date(2026, 12, 23, 18, 30, 0, 987654321, time.FixedZone("", 8*3600))
	shared := &author{Name: "Ada"}
	ordered := NewMap()
	ordered.Set("z", 1)
	ordered.Set("a", []int{2})
	var nilMap *Map
	var nilTime *time.Time

	for _, test := range []struct {
		value any
		want  string
	}{
		{nil, `null`},
		{true, `true`},
		{status("open"), `"open"`},
		{int8(-3), `-3`},
		{uint64(1<<53 - 1), `9007199254740991`},
		{int64(-(1<<53 - 1)), `-9007199254740991`},
		{float32(0.1), `0.1`},
		{1.5, `1.5`},
		{[]string{"a", "b"}, `["a","b"]`},
		{[2]bool{true, false}, `[true,false]`},
		{[]string(nil), `[]`},
		{map[string]int(nil), `{}`},
		{(*post)(nil), `null`},
		{nilMap, `null`},
		{nilTime, `null`},
		{struct{}{}, `{}`},
		{map[string]any{"b": 1, "10": 2, "a": nil}, `{"10":2,"a":null,"b":1}`},
		{map[int]string{10: "x", 2: "y"}, `{"10":"x","2":"y"}`},
		{map[status]int{"s": 1}, `{"s":1}`},
		{ordered, `{"z":1,"a":[2]}`},
		{at, `"2026-12-23T18:30:00+08:00"`},
		{&at, `"2026-12-23T18:30:00+08:00"`},
		{at.UTC(), `"2026-12-23T10:30:00+00:00"`},
		{[]*author{shared, shared}, `[{"name":"Ada","Posts":[]},{"name":"Ada","Posts":[]}]`},
		{&pointerText{"x"}, `"\u003cx\u003e"`},
		{[]pointerText{{"x"}}, `["\u003cx\u003e"]`},
		{pointerText{"x"}, `"\u003cx\u003e"`},
		{map[string]pointerText{"a": {"x"}}, `{"a":"\u003cx\u003e"}`},
		{big.NewInt(12), `12`},
		{*big.NewInt(12), `12`},
		{override{Name: "me"}, `"me"`},
		{delegating{}, `{"z":1,"a":[null]}`},
		{&delegating{}, `{"z":1,"a":[null]}`},
		{delegatingPointer{pointerText{"x"}, 1}, `"\u003cx\u003e"`},
		{generic[int]{}, `{"z":1,"a":[null]}`},
		{struct{ json.Marshaler }{}, `null`},
		{struct{ ownJSON }{}, `{"z":1,"a":[null]}`},
		{struct{ *pointerText }{}, `null`},
		{struct{ json.Marshaler }{ownJSON{}}, `{"z":1,"a":[null]}`},
		{big.NewInt(-(1<<53 - 1)), `-9007199254740991`},
		{(*big.Int)(nil), `null`},
		{struct{ *big.Int }{big.NewInt(3)}, `3`},
		{json.Number("9007199254740993.0"), `9007199254740992`},
		{day{at}, `"2026-12-23T18:30:00+08:00"`},
		{&day{at}, `"2026-12-23T18:30:00+08:00"`},
		{map[time.Time]int{at: 1}, `{"2026-12-23T18:30:00+08:00":1}`},
		{[3]uint8{255, 128, 0}, `[255,128,0]`},
		{[]small{1, 2}, `[1,2]`},
		{ownJSON{}, `{"z":1,"a":[null]}`},
		{json.RawMessage(`[1, "a"]`), `[1,"a"]`},
		{json.Number("1.50"), `1.5`},
		{
			post{base: base{ID: 7, Title: "base"}, Title: "Hi", At: at, Price: 9.99, Dash: 1, Any: []any{1}},
			`{"id":7,"Title":"base","name":null,"Posts":null,"title":"Hi","state":"","tags":[],` +
				`"at":"2026-12-23T18:30:00+08:00","Edited":null,"-":1,"Price":9.99,"Any":[1]}`,
		},
	} {
		if got, err := bound(t, test.value); err != nil || got != test.want {
			t.Errorf("%#v\ngot  %s, %v\nwant %s", test.value, got, err, test.want)
		}
	}
}

// As in encoding/json, except that omitempty has no effect.
func TestBindEmbeddedConflicts(t *testing.T) {
	type A struct{ X, Y, Z int }
	type B struct {
		X int
		Y int `json:"Y"`
	}
	type outer struct {
		A
		B
		Z int
	}
	value := outer{A{1, 2, 3}, B{4, 5}, 6}
	want, err := json.Marshal(value)
	if err != nil {
		t.Fatal(err)
	}
	if got, err := bound(t, value); err != nil || got != string(want) {
		t.Errorf("got %s, %v, want %s", got, err, want)
	}
}

func TestBindErrors(t *testing.T) {
	self := &author{Name: "Ada"}
	self.Posts = []*post{{}, {author: self}}
	list := []any{nil}
	list[0] = list
	cycle := map[string]any{}
	cycle["a b"] = cycle
	deep := any(1)
	for range 2000 {
		deep = []any{deep}
	}
	boxes := any(1)
	for range 2000 {
		boxes = box{boxes}
	}
	huge, _ := new(big.Int).SetString("-9007199254740993", 10)
	bad := NewMap()
	bad.Set("n", make(chan int))

	for _, test := range []struct {
		value any
		want  string
	}{
		{func() {}, "data.v: is a func()"},
		{map[string]any{"f": (func())(nil)}, "data.v.f: is a func()"},
		{make(chan int), "data.v: is a chan int"},
		{complex(1, 2), "data.v: is a complex128"},
		{bad, "data.v.n: is a chan int"},
		{math.NaN(), "data.v: is NaN"},
		{[]float64{1, math.Inf(1)}, "data.v[1]: is +Inf"},
		{int64(1 << 53), "data.v: is 9007199254740992, which is too large"},
		{uint64(math.MaxUint64), "data.v: is 18446744073709551615, which is too large"},
		{int64(math.MinInt64), "data.v: is -9223372036854775808, which is too large"},
		{json.Number("9007199254740993"), "data.v: is 9007199254740993, which is too large"},
		{huge, "data.v: is -9007199254740993, which is too large"},
		{[]big.Int{*huge}, "data.v[0]: is -9007199254740993, which is too large"},
		{json.Number("x"), `data.v: is a json.Number, but "x"`},
		{"\xff", "data.v: isn't valid UTF-8"},
		{map[string]int{"\xff": 1}, `data.v: has the key "\xff"`},
		{map[float64]int{1: 1}, "data.v: has keys of type float64"},
		{[]byte("x"), "data.v: is bytes"},
		{struct{ sync.Mutex }{}, "which has no exported fields"},
		{struct{ hidden }{}, "which has no exported fields"},
		{map[any]int{(*time.Time)(nil): 1}, "data.v: has a nil key"},
		{map[encoding.TextMarshaler]int{(*pointerText)(nil): 1}, "data.v: has a nil key"},
		{event{Title: "x"}, "which embeds a type with MarshalJSON"},
		{event{Title: "x", Time: &time.Time{}}, "which embeds a type with MarshalJSON"},
		{struct {
			json.Marshaler
			X int
		}{X: 1}, "which embeds a type with MarshalJSON"},
		{struct {
			json.Marshaler
			X int
		}{ownJSON{}, 1}, "which embeds a type with MarshalJSON"},
		{struct {
			ownJSON
			X int
		}{}, "which embeds a type with MarshalJSON"},
		{borrowing{}, "which embeds a type with MarshalJSON"},
		{&borrowingPointer{&delegatingPointer{}, 1}, "which embeds a type with MarshalJSON"},
		{panicking{}, "data.v: can't be converted: panic: oh no"},
		{json.RawMessage(strings.Repeat("[", 5000) + strings.Repeat("]", 5000)), "data.v: gives invalid JSON: this JSON is nested too deeply"},
		{boxes, "is nested too deeply"},
		{time.Date(12000, 1, 1, 0, 0, 0, 0, time.UTC), "data.v: is a date in the year 12000"},
		{ownJSON{fail: true}, "data.v: no luck"},
		{json.RawMessage(`{"a": }`), "data.v: gives invalid JSON"},
		{json.RawMessage(nil), ""}, // its MarshalJSON gives null
		{*NewMap(), "data.v: is a ztml.Map"},
		{self, "data.v.Posts[1].Posts: contains itself"},
		{list, "data.v[0]: contains itself"},
		{cycle, `data.v["a b"]: contains itself`},
		{deep, "is nested too deeply"},
	} {
		_, err := bound(t, test.value)
		var dataError *DataError
		switch {
		case test.want == "":
			if err != nil {
				t.Errorf("%T: %v", test.value, err)
			}
		case !errors.As(err, &dataError) || !strings.Contains(err.Error(), test.want):
			t.Errorf("%T\ngot  %.200v\nwant %s", test.value, err, test.want)
		}
	}
}

func TestRenderWithVariables(t *testing.T) {
	tmpl, err := Options{AppKeys: []string{"user"}}.compile("", `<!-- @props id --><b data-zt-fragment="row, id">{{ id }} {{ $app.user.name }}</b>`)
	if err != nil {
		t.Fatal(err)
	}
	app := map[string]any{"user": author{Name: "Ada"}}
	if got, err := tmpl.Render(&base{ID: 3}, app, Strict); err != nil || got.HTML != "<b>3 Ada</b>" {
		t.Errorf("got %q, %v", got, err)
	}
	if got, err := tmpl.RenderBlock("row", map[string]int{"id": 4}, app, Strict); err != nil || got.HTML != "<b>4 Ada</b>" {
		t.Errorf("got %q, %v", got, err)
	}
	for value, want := range map[any]string{5: "data: has to be a map or struct, not int", "x": "data: has to be"} {
		if _, err := tmpl.Render(value, nil, Strict); err == nil || !strings.HasPrefix(err.Error(), want) {
			t.Errorf("got %v, want %s", err, want)
		}
	}
	if _, err := tmpl.Render(nil, map[string]any{"user": func() {}}, Strict); err == nil || !strings.HasPrefix(err.Error(), "app.user: is a func()") {
		t.Errorf("got %v", err)
	}
}
