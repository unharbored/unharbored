package recipe

import (
	"bytes"
	"context"
	"fmt"
	"os/exec"
	"runtime"
	"strings"
)

// CommandRunner executes external commands.
//
// Everything that shells out goes through this interface so the exec-shaped
// steps are testable without a real apt or systemd, and so there is exactly
// one place to audit what the agent is allowed to run.
type CommandRunner interface {
	// Run executes name with args and returns combined output.
	Run(ctx context.Context, name string, args ...string) (output string, exitCode int, err error)
}

// ExecRunner is the production CommandRunner. With OnLine set, each line a command prints is also handed to it while
// the command runs, so a long build can be followed as it goes; the whole output is still returned at the end.
type ExecRunner struct {
	OnLine func(line string)
}

// Run implements CommandRunner.
func (r ExecRunner) Run(ctx context.Context, name string, args ...string) (string, int, error) {
	cmd := exec.CommandContext(ctx, name, args...)
	// Stopped or timed out, the whole command goes: cargo and the rustc it runs, not only the shell that started them.
	inOwnProcessGroup(cmd)
	var out []byte
	var err error
	if r.OnLine == nil {
		out, err = cmd.CombinedOutput()
	} else {
		// One writer for both streams, as CombinedOutput does: exec then never calls it from two goroutines at once.
		w := &lineWriter{onLine: r.OnLine}
		cmd.Stdout, cmd.Stderr = w, w
		err = cmd.Run()
		w.flush()
		out = w.all.Bytes()
	}
	if err != nil {
		var exitErr *exec.ExitError
		if ok := asExitError(err, &exitErr); ok {
			return string(out), exitErr.ExitCode(), nil
		}
		return string(out), -1, err
	}
	return string(out), 0, nil
}

// lineWriter keeps everything written and hands on each complete line. A carriage return ends a line too, so a
// progress bar that redraws itself arrives as its updates rather than as one endless line.
type lineWriter struct {
	onLine  func(string)
	all     bytes.Buffer
	partial []byte
}

// maxPartial is how much of a line without an end is held before it is handed on anyway.
const maxPartial = 4096

func (w *lineWriter) Write(p []byte) (int, error) {
	w.all.Write(p)
	w.partial = append(w.partial, p...)
	for {
		i := bytes.IndexAny(w.partial, "\r\n")
		if i < 0 {
			break
		}
		w.emit(w.partial[:i])
		w.partial = w.partial[i+1:]
	}
	if len(w.partial) > maxPartial {
		w.flush()
	}
	return len(p), nil
}

func (w *lineWriter) flush() {
	w.emit(w.partial)
	w.partial = nil
}

func (w *lineWriter) emit(b []byte) {
	if line := strings.TrimSpace(string(b)); line != "" {
		w.onLine(line)
	}
}

func asExitError(err error, target **exec.ExitError) bool {
	if e, ok := err.(*exec.ExitError); ok {
		*target = e
		return true
	}
	return false
}

// StepCommand runs a command, optionally guarded by a check.
//
// A bare command is not idempotent and the engine cannot make it so. Supply
// Unless to give the step a way to decide it has nothing to do: the command
// runs only when the guard exits non-zero. Without a guard the step always
// reports ActionRun, which is honest rather than convenient.
type StepCommand struct {
	StepID string
	// Name and Args are the command to run.
	Name string
	Args []string
	// Unless is an optional guard command. When it exits zero, the step is a
	// no-op.
	Unless []string
	// Description overrides the generated summary.
	Description string
	// Runner defaults to ExecRunner.
	Runner CommandRunner
}

// ID implements Step.
func (s *StepCommand) ID() string { return s.StepID }

// Describe implements Step.
func (s *StepCommand) Describe() string {
	if s.Description != "" {
		return s.Description
	}
	return fmt.Sprintf("run %s %s", s.Name, strings.Join(s.Args, " "))
}

func (s *StepCommand) runner() CommandRunner {
	if s.Runner != nil {
		return s.Runner
	}
	return ExecRunner{}
}

// satisfied reports whether the guard says there is nothing to do.
func (s *StepCommand) satisfied(ctx context.Context) (bool, error) {
	if len(s.Unless) == 0 {
		return false, nil
	}
	_, code, err := s.runner().Run(ctx, s.Unless[0], s.Unless[1:]...)
	if err != nil {
		return false, fmt.Errorf("recipe: guard %q: %w", strings.Join(s.Unless, " "), err)
	}
	return code == 0, nil
}

// Plan implements Step.
func (s *StepCommand) Plan(ctx context.Context) (Action, error) {
	ok, err := s.satisfied(ctx)
	if err != nil {
		return "", err
	}
	if ok {
		return ActionNoop, nil
	}
	return ActionRun, nil
}

// Apply implements Step.
func (s *StepCommand) Apply(ctx context.Context) (Action, error) {
	ok, err := s.satisfied(ctx)
	if err != nil {
		return "", err
	}
	if ok {
		return ActionNoop, nil
	}

	out, code, err := s.runner().Run(ctx, s.Name, s.Args...)
	if err != nil {
		return "", fmt.Errorf("recipe: run %s: %w", s.Name, err)
	}
	if code != 0 {
		return "", fmt.Errorf("recipe: %s exited %d: %s", s.Name, code, strings.TrimSpace(out))
	}
	return ActionRun, nil
}

// StepPackage declares a package as installed: with apt on Debian and Ubuntu,
// and with pkg on FreeBSD. Those are the two systems the platform runs on.
type StepPackage struct {
	StepID string
	// Name is the package.
	Name string
	// Runner defaults to ExecRunner.
	Runner CommandRunner
	// OS is "freebsd" for pkg, anything else for apt. It defaults to the system the agent runs on.
	OS string
}

// hostOS is the system a step runs on unless it is told otherwise (tests do).
func hostOS(override string) string {
	if override != "" {
		return override
	}
	return runtime.GOOS
}

// ID implements Step.
func (s *StepPackage) ID() string { return s.StepID }

// Describe implements Step.
func (s *StepPackage) Describe() string { return fmt.Sprintf("package %s installed", s.Name) }

func (s *StepPackage) runner() CommandRunner {
	if s.Runner != nil {
		return s.Runner
	}
	return ExecRunner{}
}

// installed reports whether the package manager considers the package installed.
func (s *StepPackage) installed(ctx context.Context) (bool, error) {
	if hostOS(s.OS) == "freebsd" {
		// pkg info -e exits 0 for an installed package and 1 for one that is not.
		_, code, err := s.runner().Run(ctx, "pkg", "info", "-e", s.Name)
		if err != nil {
			return false, fmt.Errorf("recipe: query package %s: %w", s.Name, err)
		}
		return code == 0, nil
	}
	out, code, err := s.runner().Run(ctx, "dpkg-query", "-W", "-f=${Status}", s.Name)
	if err != nil {
		return false, fmt.Errorf("recipe: query package %s: %w", s.Name, err)
	}
	if code != 0 {
		// dpkg-query exits non-zero for unknown packages, which is a normal
		// answer rather than a failure.
		return false, nil
	}
	// A package can be known to dpkg while removed, so match the full state.
	return strings.Contains(out, "install ok installed"), nil
}

// Plan implements Step.
func (s *StepPackage) Plan(ctx context.Context) (Action, error) {
	ok, err := s.installed(ctx)
	if err != nil {
		return "", err
	}
	if ok {
		return ActionNoop, nil
	}
	return ActionCreate, nil
}

// Apply implements Step.
func (s *StepPackage) Apply(ctx context.Context) (Action, error) {
	ok, err := s.installed(ctx)
	if err != nil {
		return "", err
	}
	if ok {
		return ActionNoop, nil
	}

	manager, args := "apt-get", []string{"install", "-y", "--no-install-recommends", s.Name}
	if hostOS(s.OS) == "freebsd" {
		manager, args = "pkg", []string{"install", "-y", s.Name}
	}
	out, code, err := s.runner().Run(ctx, manager, args...)
	if err != nil {
		return "", fmt.Errorf("recipe: install %s: %w", s.Name, err)
	}
	if code != 0 {
		return "", fmt.Errorf("recipe: %s install %s exited %d: %s", manager, s.Name, code, strings.TrimSpace(out))
	}
	return ActionCreate, nil
}

// ServiceState is the desired state of a systemd unit.
type ServiceState string

const (
	// ServiceRunning means started and enabled at boot.
	ServiceRunning ServiceState = "running"
	// ServiceStopped means stopped and disabled.
	ServiceStopped ServiceState = "stopped"
	// ServiceReloaded always issues a reload. Use it for config changes where
	// a restart would drop connections.
	ServiceReloaded ServiceState = "reloaded"
)

// StepService declares the state of a service: a systemd unit, or on FreeBSD an rc.d script.
type StepService struct {
	StepID string
	// Unit is the systemd unit name, or the rc.d script name on FreeBSD, e.g. "nginx".
	Unit string
	// State is the desired state.
	State ServiceState
	// Runner defaults to ExecRunner.
	Runner CommandRunner
	// OS is "freebsd" for service(8), anything else for systemd. It defaults to the system the agent runs on.
	OS string
}

// ID implements Step.
func (s *StepService) ID() string { return s.StepID }

// Describe implements Step.
func (s *StepService) Describe() string {
	return fmt.Sprintf("service %s %s", s.Unit, s.State)
}

func (s *StepService) runner() CommandRunner {
	if s.Runner != nil {
		return s.Runner
	}
	return ExecRunner{}
}

func (s *StepService) isActive(ctx context.Context) (bool, error) {
	if hostOS(s.OS) == "freebsd" {
		// onestatus works whether or not the service is enabled; it exits 0 only when it is running.
		_, code, err := s.runner().Run(ctx, "service", s.Unit, "onestatus")
		if err != nil {
			return false, fmt.Errorf("recipe: query service %s: %w", s.Unit, err)
		}
		return code == 0, nil
	}
	_, code, err := s.runner().Run(ctx, "systemctl", "is-active", "--quiet", s.Unit)
	if err != nil {
		return false, fmt.Errorf("recipe: query service %s: %w", s.Unit, err)
	}
	return code == 0, nil
}

// Plan implements Step.
func (s *StepService) Plan(ctx context.Context) (Action, error) {
	// A reload is unconditional by design: the caller asked for it because
	// configuration changed, and there is no way to inspect whether the
	// running process has already picked that change up.
	if s.State == ServiceReloaded {
		return ActionRun, nil
	}

	active, err := s.isActive(ctx)
	if err != nil {
		return "", err
	}
	switch s.State {
	case ServiceRunning:
		if active {
			return ActionNoop, nil
		}
		return ActionUpdate, nil
	case ServiceStopped:
		if !active {
			return ActionNoop, nil
		}
		return ActionUpdate, nil
	default:
		return "", fmt.Errorf("recipe: unknown service state %q", s.State)
	}
}

// Apply implements Step.
func (s *StepService) Apply(ctx context.Context) (Action, error) {
	action, err := s.Plan(ctx)
	if err != nil {
		return "", err
	}
	if action == ActionNoop {
		return ActionNoop, nil
	}

	if hostOS(s.OS) == "freebsd" {
		return action, s.applyFreeBSD(ctx)
	}

	var args []string
	switch s.State {
	case ServiceRunning:
		args = []string{"enable", "--now", s.Unit}
	case ServiceStopped:
		args = []string{"disable", "--now", s.Unit}
	case ServiceReloaded:
		args = []string{"reload", s.Unit}
	}

	out, code, err := s.runner().Run(ctx, "systemctl", args...)
	if err != nil {
		return "", fmt.Errorf("recipe: systemctl %s: %w", s.Unit, err)
	}
	if code != 0 {
		return "", fmt.Errorf("recipe: systemctl %s exited %d: %s", strings.Join(args, " "), code, strings.TrimSpace(out))
	}
	return action, nil
}

// applyFreeBSD brings an rc.d service to the state: enabling it in rc.conf is what makes it start at boot, and
// the "one" commands act whether or not it is enabled.
func (s *StepService) applyFreeBSD(ctx context.Context) error {
	var commands [][]string
	switch s.State {
	case ServiceRunning:
		commands = [][]string{{s.Unit, "enable"}, {s.Unit, "onestart"}}
	case ServiceStopped:
		commands = [][]string{{s.Unit, "onestop"}, {s.Unit, "disable"}}
	case ServiceReloaded:
		commands = [][]string{{s.Unit, "onereload"}}
	}
	for _, args := range commands {
		out, code, err := s.runner().Run(ctx, "service", args...)
		if err != nil {
			return fmt.Errorf("recipe: service %s: %w", strings.Join(args, " "), err)
		}
		if code != 0 {
			return fmt.Errorf("recipe: service %s exited %d: %s", strings.Join(args, " "), code, strings.TrimSpace(out))
		}
	}
	return nil
}
