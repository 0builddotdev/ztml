package ztml

import (
	"fmt"
	"strings"
	"sync"
	"testing"
)

// Stacks and once belong to one render, also when many run at the same time.
func TestStacksArePerRender(t *testing.T) {
	tmpl, err := Compile(`<!-- @props n --><template data-zt-stack="a"></template>|` +
		`<template data-zt-for="i in (1..3)"><template data-zt-push="a" data-zt-once="k">{{ n }}</template></template>` +
		`<template data-zt-push="b">{{ n }}!</template>`)
	if err != nil {
		t.Fatal(err)
	}
	var wait sync.WaitGroup
	for n := range 200 {
		wait.Go(func() {
			got, err := tmpl.Render(map[string]int{"n": n}, nil, Strict)
			if err != nil || got.HTML != fmt.Sprint(n, "|") || len(got.Stacks) != 1 || got.Stacks[0] != (Stack{"b", fmt.Sprint(n, "!")}) {
				t.Errorf("got %+v, %v for %d", got, err, n)
			}
		})
	}
	wait.Wait()
}

func TestNoOutputOnError(t *testing.T) {
	tmpl, err := Compile(`<!-- @props m -->a<template data-zt-push="b">1</template>{{ m.x }}`)
	if err != nil {
		t.Fatal(err)
	}
	got, err := tmpl.Render(map[string]any{"m": map[string]any{}}, nil, Strict)
	if err == nil || got.HTML != "" || got.Stacks != nil {
		t.Errorf("got %+v, %v", got, err)
	}
}

// Many pushes must not copy the stack again and again.
func TestManyPushes(t *testing.T) {
	tmpl, err := Compile(`<template data-zt-stack="a"></template><template data-zt-for="i in (1..10000)"><template data-zt-push="a">0123456789</template></template>`)
	if err != nil {
		t.Fatal(err)
	}
	got, err := tmpl.Render(nil, nil, Strict)
	if err != nil || got.HTML != strings.Repeat("0123456789", 10000) {
		t.Errorf("got %d bytes, %v", len(got.HTML), err)
	}
}
