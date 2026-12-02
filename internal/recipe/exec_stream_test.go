package recipe

import (
	"context"
	"testing"
	"time"
)

func TestExecRunnerHandsOnEachLineAndStillReturnsTheWholeOutput(t *testing.T) {
	var lines []string
	out, code, err := ExecRunner{OnLine: func(l string) { lines = append(lines, l) }}.Run(context.Background(), "sh", "-c", `printf 'one\ntwo\r50%%\r100%%\n'; echo three >&2; printf 'no end'`)
	if err != nil || code != 0 {
		t.Fatalf("run: %v %d", err, code)
	}
	want := []string{"one", "two", "50%", "100%", "three", "no end"}
	if len(lines) != len(want) {
		t.Fatalf("lines %q", lines)
	}
	for i := range want {
		if lines[i] != want[i] {
			t.Fatalf("lines %q", lines)
		}
	}
	if out != "one\ntwo\r50%\r100%\nthree\nno end" {
		t.Fatalf("output %q", out)
	}
}

func TestAStoppedCommandTakesTheProcessesItStartedWithIt(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	time.AfterFunc(300*time.Millisecond, cancel)

	start := time.Now()
	// The shell starts a child that would outlive it, as cargo's rustc does, and both hold the output pipe.
	_, _, _ = ExecRunner{OnLine: func(string) {}}.Run(ctx, "sh", "-c", "sleep 30 & sleep 30")
	if d := time.Since(start); d > 5*time.Second {
		t.Fatalf("stopping took %s: the child kept the command alive", d)
	}
}
