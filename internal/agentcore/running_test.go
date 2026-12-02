package agentcore

import (
	"context"
	"errors"
	"testing"
)

func TestCancelRunningStopsWhatIsRunningAndNotWhatHasEnded(t *testing.T) {
	r := newRunningCommands()
	build, stopBuild := context.WithCancelCause(context.Background())
	done, stopDone := context.WithCancelCause(context.Background())
	r.add(stopBuild)
	r.add(stopDone)() // ended: removed before the cancel arrives

	if n := r.stopAll(errStoppedOnRequest); n != 1 {
		t.Fatalf("stopped %d, want 1", n)
	}
	if !errors.Is(context.Cause(build), errStoppedOnRequest) {
		t.Fatalf("build not stopped: %v", context.Cause(build))
	}
	if done.Err() != nil {
		t.Fatalf("an ended command was stopped")
	}
}
