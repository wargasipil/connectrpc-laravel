// Command server-launcher starts the PHP conformance server for the
// Connect conformance runner.
//
// The runner writes a ServerCompatRequest to stdin (a 4-byte big-endian
// length, then the message). The launcher starts
//
//	php -S 127.0.0.1:<free port> conformance/server/index.php
//
// waits until it accepts connections, writes a ServerCompatResponse with
// the host and port to stdout, and keeps running until the runner stops it.
// The PHP server is stopped with it.
//
// It only needs the few fields it uses, so it decodes and encodes them
// with protowire instead of generated code.
package main

import (
	"bufio"
	"encoding/binary"
	"errors"
	"flag"
	"fmt"
	"io"
	"net"
	"os"
	"os/exec"
	"os/signal"
	"regexp"
	"strconv"
	"syscall"
	"time"

	"google.golang.org/protobuf/encoding/protowire"
)

func main() {
	php := flag.String("php", "php", "the PHP binary")
	router := flag.String("router", "conformance/server/index.php", "the router script for php -S")
	flag.Parse()
	if err := run(*php, *router); err != nil {
		fmt.Fprintln(os.Stderr, "server-launcher:", err)
		os.Exit(1)
	}
}

func run(php, router string) error {
	request, err := readDelimited(os.Stdin)
	if err != nil {
		return fmt.Errorf("reading the server request: %w", err)
	}
	receiveLimit, useTLS, err := parseRequest(request)
	if err != nil {
		return err
	}
	if useTLS {
		return errors.New("TLS is not supported")
	}

	port, err := freePort()
	if err != nil {
		return err
	}
	address := "127.0.0.1:" + strconv.Itoa(port)
	cmd := exec.Command(php, "-S", address, router)
	cmd.Env = os.Environ()
	if receiveLimit > 0 {
		cmd.Env = append(cmd.Env, "CONNECT_MAX_MESSAGE_SIZE="+strconv.FormatUint(receiveLimit, 10))
	}
	cmd.Stdin = nil
	cmd.Stdout = os.Stderr
	// A plain pipe rather than cmd.StderrPipe, so cmd.Wait does not close
	// it while lines are still being read.
	stderr, stderrWriter, err := os.Pipe()
	if err != nil {
		return err
	}
	cmd.Stderr = stderrWriter
	if err := startInGroup(cmd); err != nil {
		return fmt.Errorf("starting php -S: %w", err)
	}
	_ = stderrWriter.Close()
	defer stopGroup(cmd)
	go forwardErrors(stderr)

	exited := make(chan error, 1)
	go func() { exited <- cmd.Wait() }()
	if err := waitForPort(address, exited); err != nil {
		return err
	}

	response := protowire.AppendTag(nil, 1, protowire.BytesType)
	response = protowire.AppendString(response, "127.0.0.1")
	response = protowire.AppendTag(response, 2, protowire.VarintType)
	response = protowire.AppendVarint(response, uint64(port))
	if err := writeDelimited(os.Stdout, response); err != nil {
		return fmt.Errorf("writing the server response: %w", err)
	}

	signals := make(chan os.Signal, 1)
	signal.Notify(signals, os.Interrupt, syscall.SIGTERM)
	select {
	case <-signals:
		return nil
	case err := <-exited:
		return fmt.Errorf("php -S exited: %v", err)
	}
}

// parseRequest reads use_tls (4) and message_receive_limit (6) from a
// connectrpc.conformance.v1.ServerCompatRequest.
func parseRequest(data []byte) (receiveLimit uint64, useTLS bool, err error) {
	for len(data) > 0 {
		number, kind, n := protowire.ConsumeTag(data)
		if n < 0 {
			return 0, false, protowire.ParseError(n)
		}
		data = data[n:]
		if kind == protowire.VarintType && (number == 4 || number == 6) {
			value, n := protowire.ConsumeVarint(data)
			if n < 0 {
				return 0, false, protowire.ParseError(n)
			}
			data = data[n:]
			if number == 4 {
				useTLS = value != 0
			} else {
				receiveLimit = value
			}
			continue
		}
		n = protowire.ConsumeFieldValue(number, kind, data)
		if n < 0 {
			return 0, false, protowire.ParseError(n)
		}
		data = data[n:]
	}
	return receiveLimit, useTLS, nil
}

func readDelimited(r io.Reader) ([]byte, error) {
	var size [4]byte
	if _, err := io.ReadFull(r, size[:]); err != nil {
		return nil, err
	}
	data := make([]byte, binary.BigEndian.Uint32(size[:]))
	_, err := io.ReadFull(r, data)
	return data, err
}

func writeDelimited(w io.Writer, data []byte) error {
	var size [4]byte
	binary.BigEndian.PutUint32(size[:], uint32(len(data)))
	if _, err := w.Write(size[:]); err != nil {
		return err
	}
	_, err := w.Write(data)
	return err
}

func freePort() (int, error) {
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		return 0, err
	}
	defer listener.Close()
	return listener.Addr().(*net.TCPAddr).Port, nil
}

func waitForPort(address string, exited <-chan error) error {
	deadline := time.Now().Add(20 * time.Second)
	for time.Now().Before(deadline) {
		select {
		case err := <-exited:
			return fmt.Errorf("php -S exited before it was ready: %v", err)
		default:
		}
		conn, err := net.DialTimeout("tcp", address, 200*time.Millisecond)
		if err == nil {
			_ = conn.Close()
			return nil
		}
		time.Sleep(50 * time.Millisecond)
	}
	return fmt.Errorf("php -S did not listen on %s in time", address)
}

// The built-in server logs every connection; only other lines (PHP
// errors, Laravel's stderr log) are passed on.
var accessLog = regexp.MustCompile(`^\[[^\]]+\] 127\.0\.0\.1:\d+ (Accepted|Closing|Closed without sending a request|\[\d+\]:)|Development Server \(http`)

func forwardErrors(r io.Reader) {
	scanner := bufio.NewScanner(r)
	scanner.Buffer(make([]byte, 64*1024), 1024*1024)
	for scanner.Scan() {
		line := scanner.Text()
		if !accessLog.MatchString(line) {
			fmt.Fprintln(os.Stderr, line)
		}
	}
}
