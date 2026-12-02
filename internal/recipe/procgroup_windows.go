//go:build windows

package recipe

import "os/exec"

// inOwnProcessGroup does nothing on Windows, where the agent does not run.
func inOwnProcessGroup(*exec.Cmd) {}
