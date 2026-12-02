//go:build !windows

package recipe

import (
	"os/exec"
	"syscall"
	"time"
)

// inOwnProcessGroup starts the command as the leader of a process group, and has a cancelled context kill the whole
// group. Killing only the shell would leave a build it started running on, holding the output pipe open.
func inOwnProcessGroup(cmd *exec.Cmd) {
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	cmd.Cancel = func() error { return syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL) }
	cmd.WaitDelay = 10 * time.Second
}
