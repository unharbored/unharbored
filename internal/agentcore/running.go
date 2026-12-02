package agentcore

import (
	"context"
	"errors"
	"sync"
)

// errStoppedOnRequest is why a command ended when cancel_running stopped it.
var errStoppedOnRequest = errors.New("stopped on request from the control plane")

// runningCommands are the commands in progress, each with the function that stops it.
type runningCommands struct {
	mu    sync.Mutex
	next  int
	stops map[int]context.CancelCauseFunc
}

func newRunningCommands() *runningCommands {
	return &runningCommands{stops: map[int]context.CancelCauseFunc{}}
}

// add records a running command and returns what to call when it ends.
func (r *runningCommands) add(stop context.CancelCauseFunc) func() {
	r.mu.Lock()
	id := r.next
	r.next++
	r.stops[id] = stop
	r.mu.Unlock()
	return func() {
		r.mu.Lock()
		delete(r.stops, id)
		r.mu.Unlock()
	}
}

// stopAll stops every running command and says how many there were.
func (r *runningCommands) stopAll(cause error) int {
	r.mu.Lock()
	defer r.mu.Unlock()
	for _, stop := range r.stops {
		stop(cause)
	}
	return len(r.stops)
}
