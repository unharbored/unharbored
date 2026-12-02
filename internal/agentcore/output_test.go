package agentcore

import (
	"strings"
	"sync"
	"testing"
	"time"
)

func TestOutputBatcherSendsLinesTogetherAndCutsOffAFlood(t *testing.T) {
	var mu sync.Mutex
	var sent []string
	b := newOutputBatcher(time.Hour, func(text string) { mu.Lock(); sent = append(sent, text); mu.Unlock() })

	b.add("Compiling serde v1.0.0")
	b.add("Compiling tokio v1.40.0")
	b.flush()
	if len(sent) != 1 || sent[0] != "Compiling serde v1.0.0\nCompiling tokio v1.40.0" {
		t.Fatalf("one batch of both lines, got %q", sent)
	}

	sent = nil
	b = newOutputBatcher(time.Hour, func(text string) { mu.Lock(); sent = append(sent, text); mu.Unlock() })
	for i := 0; i < maxOutputLines+50; i++ {
		b.add("line")
	}
	b.close()
	all := strings.Split(strings.Join(sent, "\n"), "\n")
	if len(all) != maxOutputLines+1 || !strings.Contains(all[len(all)-1], "not shown") {
		t.Fatalf("want %d lines and a note, got %d ending %q", maxOutputLines, len(all), all[len(all)-1])
	}
}
