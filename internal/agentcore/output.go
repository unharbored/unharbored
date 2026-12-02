package agentcore

import (
	"fmt"
	"strings"
	"sync"
	"time"
)

// Limits on the output sent while a command runs. The whole output still comes back with the result; these keep
// a chatty build from flooding the session and the operation's log.
const (
	maxOutputLines    = 3000
	maxOutputLineSize = 400
	maxOutputBatch    = 200
)

// outputBatcher collects the lines a running command prints and sends them every interval, or sooner when a batch
// is full. A command quiet for a while sends nothing; one that prints too much is cut off with a note saying so.
type outputBatcher struct {
	mu      sync.Mutex
	lines   []string
	total   int
	cut     bool
	send    func(text string)
	stop    chan struct{}
	stopped sync.Once
}

func newOutputBatcher(interval time.Duration, send func(text string)) *outputBatcher {
	b := &outputBatcher{send: send, stop: make(chan struct{})}
	go func() {
		t := time.NewTicker(interval)
		defer t.Stop()
		for {
			select {
			case <-t.C:
				b.flush()
			case <-b.stop:
				return
			}
		}
	}()
	return b
}

func (b *outputBatcher) add(line string) {
	b.mu.Lock()
	if b.total >= maxOutputLines {
		if !b.cut {
			b.cut = true
			b.lines = append(b.lines, fmt.Sprintf("… more output is not shown here (over %d lines)", maxOutputLines))
		}
		b.mu.Unlock()
		return
	}
	if len(line) > maxOutputLineSize {
		line = line[:maxOutputLineSize] + "…"
	}
	b.lines = append(b.lines, line)
	b.total++
	full := len(b.lines) >= maxOutputBatch
	b.mu.Unlock()
	if full {
		b.flush()
	}
}

// flush sends what has been collected, if anything.
func (b *outputBatcher) flush() {
	b.mu.Lock()
	if len(b.lines) == 0 {
		b.mu.Unlock()
		return
	}
	text := strings.Join(b.lines, "\n")
	b.lines = nil
	b.mu.Unlock()
	b.send(text)
}

// close sends what is left and stops the timer.
func (b *outputBatcher) close() {
	b.stopped.Do(func() { close(b.stop) })
	b.flush()
}
