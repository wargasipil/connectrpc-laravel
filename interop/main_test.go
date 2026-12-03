// Package interop checks wargasipil/connectrpc-laravel against connect-go,
// the reference implementation of Connect:
//
//   - server_test.go: connect-go clients (Connect binary and JSON, GET,
//     gRPC-Web, gzip, streams, errors) call the PHP server, which runs
//     the test app (tests/Server/index.php) under `php -S` on loopback.
//   - client_test.go: the generated PHP client (interop/php/client.php)
//     calls a connect-go server on loopback.
//
// Run from this folder: go test -timeout 10m ./...
// PHP must be on PATH, and `composer install` done in the package root.
package interop

import (
	"fmt"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"testing"
	"time"
)

// phpBaseURL is the PHP test app, without a trailing slash.
var phpBaseURL string

// packageRoot is the folder of composer.json.
var packageRoot string

func TestMain(m *testing.M) {
	os.Exit(run(m))
}

func run(m *testing.M) int {
	root, err := filepath.Abs("..")
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		return 1
	}
	packageRoot = root
	port, err := freePort()
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		return 1
	}
	addr := fmt.Sprintf("127.0.0.1:%d", port)
	cmd := exec.Command(phpBinary(), "-S", addr, filepath.Join("tests", "Server", "index.php"))
	cmd.Dir = root
	cmd.Env = append(os.Environ(), "CONNECT_MAX_MESSAGE_SIZE=1048576", "CONNECT_MAX_DECOMPRESSED_SIZE=1048576")
	if runtime.GOOS != "windows" {
		// PHP's built-in server can fork workers on Linux and macOS, so
		// concurrent calls (streams next to unary calls) don't queue.
		cmd.Env = append(cmd.Env, "PHP_CLI_SERVER_WORKERS=4")
	}
	if os.Getenv("INTEROP_VERBOSE") != "" {
		cmd.Stdout = os.Stdout
		cmd.Stderr = os.Stderr
	}
	if err := cmd.Start(); err != nil {
		fmt.Fprintln(os.Stderr, "start php -S:", err)
		return 1
	}
	defer func() {
		_ = cmd.Process.Kill()
		_, _ = cmd.Process.Wait()
	}()
	phpBaseURL = "http://" + addr
	if err := waitForServer(phpBaseURL); err != nil {
		fmt.Fprintln(os.Stderr, err)
		return 1
	}
	return m.Run()
}

func phpBinary() string {
	if php := os.Getenv("PHP_BINARY"); php != "" {
		return php
	}
	return "php"
}

func freePort() (int, error) {
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		return 0, err
	}
	defer listener.Close()
	return listener.Addr().(*net.TCPAddr).Port, nil
}

func waitForServer(base string) error {
	deadline := time.Now().Add(20 * time.Second)
	for time.Now().Before(deadline) {
		resp, err := http.Get(base + "/")
		if err == nil {
			resp.Body.Close()
			return nil
		}
		time.Sleep(100 * time.Millisecond)
	}
	return fmt.Errorf("php -S did not answer at %s", base)
}
