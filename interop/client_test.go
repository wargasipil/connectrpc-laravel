package interop

import (
	"context"
	"encoding/hex"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"strings"
	"testing"
	"time"

	"connectrpc.com/connect"

	fixturev1 "github.com/wargasipil/connectrpc-laravel/interop/gen/fixture/v1"
	"github.com/wargasipil/connectrpc-laravel/interop/gen/fixture/v1/fixturev1connect"
)

// goEcho is a connect-go implementation of fixture.v1.EchoService that
// behaves like the PHP test handler.
type goEcho struct{}

func (goEcho) Echo(ctx context.Context, req *connect.Request[fixturev1.EchoRequest]) (*connect.Response[fixturev1.EchoResponse], error) {
	if req.Msg.DelayMs > 0 {
		select {
		case <-time.After(time.Duration(req.Msg.DelayMs) * time.Millisecond):
		case <-ctx.Done():
			return nil, connect.NewError(connect.CodeDeadlineExceeded, ctx.Err())
		}
	}
	codec := "proto"
	if strings.Contains(req.Header().Get("Content-Type"), "json") || req.Peer().Query.Get("encoding") == "json" {
		codec = "json"
	}
	var timeoutMs int64
	if deadline, ok := ctx.Deadline(); ok {
		timeoutMs = time.Until(deadline).Milliseconds()
	}
	headers := map[string]string{}
	for name, values := range req.Header() {
		lower := strings.ToLower(name)
		if !strings.HasPrefix(lower, "x-test-") {
			continue
		}
		if strings.HasSuffix(lower, "-bin") {
			raw, _ := connect.DecodeBinaryHeader(values[0])
			headers[lower] = hex.EncodeToString(raw)
			continue
		}
		headers[lower] = strings.Join(values, ",")
	}
	res := connect.NewResponse(&fixturev1.EchoResponse{
		Text:        req.Msg.Text,
		Number:      req.Msg.Number,
		Blob:        req.Msg.Blob,
		Tags:        req.Msg.Tags,
		Protocol:    "connect",
		Codec:       codec,
		TimeoutMs:   timeoutMs,
		HttpMethod:  req.HTTPMethod(),
		TestHeaders: headers,
	})
	res.Header().Set("X-Echo-Text", req.Msg.Text)
	res.Trailer().Set("X-Echo-Trailer", "done")
	return res, nil
}

func (g goEcho) Get(ctx context.Context, req *connect.Request[fixturev1.EchoRequest]) (*connect.Response[fixturev1.EchoResponse], error) {
	return g.Echo(ctx, req)
}

func (goEcho) Count(ctx context.Context, req *connect.Request[fixturev1.CountRequest], stream *connect.ServerStream[fixturev1.CountResponse]) error {
	stream.ResponseHeader().Set("X-Count", "3")
	for i := int32(1); i <= req.Msg.Count; i++ {
		if req.Msg.DelayMs > 0 {
			time.Sleep(time.Duration(req.Msg.DelayMs) * time.Millisecond)
		}
		if err := stream.Send(&fixturev1.CountResponse{Number: i, Padding: strings.Repeat("x", 2000)}); err != nil {
			return err
		}
	}
	stream.ResponseTrailer().Set("X-Total", "3")
	if req.Msg.FailCode != "" {
		var code connect.Code
		if err := code.UnmarshalText([]byte(req.Msg.FailCode)); err != nil {
			return err
		}
		err := connect.NewError(code, errors.New(req.Msg.FailMessage))
		if detail, derr := connect.NewErrorDetail(&fixturev1.ErrorInfo{Reason: "COUNT_FAILED", Domain: "fixture"}); derr == nil {
			err.AddDetail(detail)
		}
		return err
	}
	return nil
}

func (goEcho) Fail(_ context.Context, req *connect.Request[fixturev1.FailRequest]) (*connect.Response[fixturev1.EchoResponse], error) {
	var code connect.Code
	if err := code.UnmarshalText([]byte(req.Msg.Code)); err != nil {
		return nil, err
	}
	err := connect.NewError(code, errors.New(req.Msg.Message))
	if req.Msg.WithDetail {
		detail, _ := connect.NewErrorDetail(&fixturev1.ErrorInfo{Reason: "TEST_REASON", Domain: "fixture"})
		err.AddDetail(detail)
	}
	err.Meta().Set("X-Error-Meta", "meta-value")
	return nil, err
}

func (goEcho) Collect(context.Context, *connect.ClientStream[fixturev1.EchoRequest]) (*connect.Response[fixturev1.EchoResponse], error) {
	return nil, connect.NewError(connect.CodeUnimplemented, nil)
}

func (goEcho) Chat(context.Context, *connect.BidiStream[fixturev1.EchoRequest, fixturev1.EchoResponse]) error {
	return connect.NewError(connect.CodeUnimplemented, nil)
}

type phpResult struct {
	Text        string            `json:"text"`
	Number      string            `json:"number"`
	Blob        string            `json:"blob"`
	Codec       string            `json:"codec"`
	HTTPMethod  string            `json:"http_method"`
	TimeoutMs   int64             `json:"timeout_ms"`
	TestHeaders map[string]string `json:"test_headers"`
	Header      *string           `json:"header"`
	Trailer     *string           `json:"trailer"`
	Same        bool              `json:"same"`
	Numbers     []int             `json:"numbers"`
	Response    string            `json:"response"`
	Exception   string            `json:"exception"`
	Error       *struct {
		Code    string   `json:"code"`
		Message string   `json:"message"`
		Details []string `json:"details"`
		Reason  *string  `json:"reason"`
		Meta    *string  `json:"meta"`
	} `json:"error"`
}

func TestPHPClient(t *testing.T) {
	mux := http.NewServeMux()
	mux.Handle(fixturev1connect.NewEchoServiceHandler(goEcho{}))
	server := httptest.NewServer(mux) // listens on 127.0.0.1
	defer server.Close()

	cmd := exec.Command(phpBinary(), "interop/php/client.php", server.URL)
	cmd.Dir = packageRoot
	out, err := cmd.Output()
	if err != nil {
		var exit *exec.ExitError
		if errors.As(err, &exit) {
			t.Fatalf("client.php: %v\n%s\n%s", err, exit.Stderr, out)
		}
		t.Fatalf("client.php: %v", err)
	}
	var results map[string]phpResult
	if os.Getenv("INTEROP_VERBOSE") != "" {
		t.Logf("client.php printed:\n%s", out)
	}
	if err := json.Unmarshal(out, &results); err != nil {
		t.Fatalf("decode %s: %v", out, err)
	}
	for name, r := range results {
		if r.Exception != "" {
			t.Errorf("%s: PHP exception %s", name, r.Exception)
		}
	}

	for _, name := range []string{"unary_proto", "unary_json"} {
		r := results[name]
		if r.Error != nil {
			t.Fatalf("%s: %+v", name, *r.Error)
		}
		wantCodec := strings.TrimPrefix(name, "unary_")
		if r.Number != "1099511627776" || r.Blob != "0001ff" || r.Codec != wantCodec || r.HTTPMethod != "POST" {
			t.Errorf("%s: %+v", name, r)
		}
		if r.TestHeaders["x-test-plain"] != "plain value" || r.TestHeaders["x-test-data-bin"] != "090807" {
			t.Errorf("%s: request headers seen by the server = %v", name, r.TestHeaders)
		}
		if r.Header == nil || *r.Header != r.Text || r.Trailer == nil || *r.Trailer != "done" {
			t.Errorf("%s: header %v trailer %v", name, r.Header, r.Trailer)
		}
	}
	if r := results["unary_proto"]; r.Text != "héllo" {
		t.Errorf("unary_proto text = %q", r.Text)
	}
	for _, name := range []string{"get_proto", "get_json"} {
		if r := results[name]; r.Error != nil || r.HTTPMethod != "GET" {
			t.Errorf("%s: %+v %+v", name, r, r.Error)
		}
	}
	if r := results["timeout_seen"]; r.TimeoutMs < 3000 || r.TimeoutMs > 5000 {
		t.Errorf("timeout_seen: server saw %d ms", r.TimeoutMs)
	}
	if r := results["timeout_exceeded"]; r.Error == nil || r.Error.Code != "deadline_exceeded" {
		t.Errorf("timeout_exceeded: %+v", r.Error)
	}
	if r := results["gzip"]; !r.Same || r.Error != nil {
		t.Errorf("gzip: %+v %+v", r, r.Error)
	}
	for _, name := range []string{"stream_proto", "stream_json", "stream_gzip"} {
		r := results[name]
		if r.Error != nil || len(r.Numbers) != 3 || r.Numbers[2] != 3 {
			t.Errorf("%s: %+v %+v", name, r, r.Error)
		}
		if r.Header == nil || *r.Header != "3" || r.Trailer == nil || *r.Trailer != "3" {
			t.Errorf("%s: header %v trailer %v", name, r.Header, r.Trailer)
		}
	}
	if r := results["stream_error"]; r.Error == nil || r.Error.Code != "resource_exhausted" || r.Error.Message != "out of numbers" ||
		len(r.Numbers) != 2 || r.Error.Reason == nil || *r.Error.Reason != "COUNT_FAILED" {
		t.Errorf("stream_error: %+v %+v", r, r.Error)
	}
	if r := results["stream_stop_early"]; r.Error != nil || len(r.Numbers) != 2 {
		t.Errorf("stream_stop_early: %+v %+v", r, r.Error)
	}
	for name, code := range map[string]string{"error_proto": "not_found", "error_json": "permission_denied"} {
		r := results[name]
		if r.Error == nil || r.Error.Code != code || len(r.Error.Details) != 1 || r.Error.Details[0] != "fixture.v1.ErrorInfo" ||
			r.Error.Reason == nil || *r.Error.Reason != "TEST_REASON" || r.Error.Meta == nil || *r.Error.Meta != "meta-value" {
			t.Errorf("%s: %+v", name, r.Error)
		}
	}
	if r := results["error_proto"]; r.Error != nil && r.Error.Message != "no such thing ✓" {
		t.Errorf("error_proto message = %q", r.Error.Message)
	}
	if r := results["unavailable"]; r.Error == nil || r.Error.Code != "unavailable" {
		t.Errorf("unavailable: %+v", r.Error)
	}
}
