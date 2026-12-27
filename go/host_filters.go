package ztml

import (
	"fmt"
	"unicode/utf8"
)

// Funcs supplies the host filter functions for one render (SPEC §10).
// Functions are never retained after a render finishes.
type Funcs struct {
	URL   func(path string) (string, error)
	Asset func(path string) (string, error)
	// T receives numbers in params as float64, so fmt.Sprint formats 1000000 as
	// 1e+06; use strconv.FormatFloat(n, 'f', -1, 64) when writing a custom T.
	T func(text string, params *Map) (string, error)
}

// RenderOptions configures a call to Template.RenderWith.
type RenderOptions struct {
	App   any
	Mode  Mode
	Block string
	Funcs Funcs
}

var hostFilterArity = map[string][2]int{
	"url":   {0, 0},
	"asset": {0, 0},
	"t":     {0, 1},
}

func prepareHostFilters(names []string) (map[string]bool, error) {
	if len(names) == 0 {
		return nil, nil
	}
	enabled := map[string]bool{}
	for _, name := range names {
		if _, ok := hostFilterArity[name]; !ok {
			return nil, fmt.Errorf("ztml: unknown host filter %q (allowed: url, asset, t)", name)
		}
		enabled[name] = true
	}
	return enabled, nil
}

func checkHostFuncs(enabled map[string]bool, funcs Funcs) error {
	if enabled["url"] && funcs.URL == nil {
		return fmt.Errorf("ztml: host filter \"url\" is enabled but Funcs.URL is nil")
	}
	if enabled["asset"] && funcs.Asset == nil {
		return fmt.Errorf("ztml: host filter \"asset\" is enabled but Funcs.Asset is nil")
	}
	if enabled["t"] && funcs.T == nil {
		return fmt.Errorf("ztml: host filter \"t\" is enabled but Funcs.T is nil")
	}
	return nil
}

func (r *renderer) evalHostFilter(name string, offset int, input any, args []any) (any, error) {
	s, ok := input.(string)
	if !ok {
		return nil, r.fail(offset, TypeError, "this filter needs a string")
	}
	var (
		out string
		err error
	)
	switch name {
	case "url":
		out, err = r.funcs.URL(s)
	case "asset":
		out, err = r.funcs.Asset(s)
	case "t":
		params := NewMap()
		if len(args) == 1 {
			m, ok := args[0].(*Map)
			if !ok {
				return nil, r.fail(offset, TypeError, "t expects a map of scalar values")
			}
			for _, k := range m.Keys() {
				v, _ := m.Get(k)
				switch v.(type) {
				case nil, bool, float64, string:
					params.Set(k, v)
				default:
					return nil, r.fail(offset, TypeError, "t parameter values must be scalar")
				}
			}
		}
		out, err = r.funcs.T(s, params)
	default:
		return nil, fmt.Errorf("ztml: unknown host filter %q", name)
	}
	if err != nil {
		zerr := r.file.errorAt(offset, ValueError, err.Error())
		zerr.cause = err
		return nil, zerr
	}
	if !utf8.ValidString(out) {
		return nil, fmt.Errorf("ztml: host filter %q returned invalid UTF-8", name)
	}
	return out, nil
}
