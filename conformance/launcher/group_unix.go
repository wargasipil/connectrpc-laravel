//go:build !windows

package main

import (
	"os/exec"
	"syscall"
)

// The PHP server (and the workers PHP_CLI_SERVER_WORKERS starts) runs in
// its own process group, so stopping the launcher stops all of them.
func startInGroup(cmd *exec.Cmd) error {
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	return cmd.Start()
}

func stopGroup(cmd *exec.Cmd) {
	if cmd.Process != nil {
		_ = syscall.Kill(-cmd.Process.Pid, syscall.SIGTERM)
	}
}
