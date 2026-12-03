package interop

import (
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"io"
	"net/http"
	"strings"
	"testing"
	"time"

	"connectrpc.com/connect"

	fixturev1 "github.com/wargasipil/connectrpc-laravel/interop/gen/fixture/v1"
	"github.com/wargasipil/connectrpc-laravel/interop/gen/fixture/v1/fixturev1connect"
)

type variant struct {
	name     string
	protocol string // what the PHP handler reports
	codec    string
	opts     []connect.ClientOption
}

func variants() []variant {
	return []variant{
		{"connect-proto", "connect", "proto", nil},
		{"connect-json", "connect", "json", []connect.ClientOption{connect.WithProtoJSON()}},
		{"grpcweb-proto", "grpc-web", "proto", []connect.ClientOption{connect.WithGRPCWeb()}},
		{"grpcweb-json", "grpc-web", "json", []connect.ClientOption{connect.WithGRPCWeb(), connect.WithProtoJSON()}},
	}
}

func client(t *testing.T, prefix string, opts ...connect.ClientOption) fixturev1connect.EchoServiceClient {
	t.Helper()
	return fixturev1connect.NewEchoServiceClient(http.DefaultClient, phpBaseURL+prefix, opts...)
}

func TestUnary(t *testing.T) {
	for _, v := range variants() {
		t.Run(v.name, func(t *testing.T) {
			c := client(t, "/api", v.opts...)
			req := connect.NewRequest(&fixturev1.EchoRequest{
				Text:   "héllo",
				Number: 1 << 40,
				Blob:   []byte{0, 1, 2, 255},
				Tags:   []string{"a", "b"},
			})
			req.Header().Set("X-Test-Plain", "plain value")
			req.Header().Set("X-Test-Data-Bin", connect.EncodeBinaryHeader([]byte{9, 8, 7}))
			res, err := c.Echo(context.Background(), req)
			if err != nil {
				t.Fatalf("Echo: %v", err)
			}
			m := res.Msg
			if m.Text != "héllo" || m.Number != 1<<40 || !bytes.Equal(m.Blob, []byte{0, 1, 2, 255}) || strings.Join(m.Tags, ",") != "a,b" {
				t.Fatalf("echo mismatch: %v", m)
			}
			if m.Protocol != v.protocol || m.Codec != v.codec || m.HttpMethod != "POST" {
				t.Fatalf("protocol/codec/method = %s/%s/%s, want %s/%s/POST", m.Protocol, m.Codec, m.HttpMethod, v.protocol, v.codec)
			}
			if m.TestHeaders["x-test-plain"] != "plain value" || m.TestHeaders["x-test-data-bin"] != "090807" {
				t.Fatalf("test headers = %v", m.TestHeaders)
			}
			if got := res.Header().Get("X-Echo-Text"); got != "héllo" && got != "h\u00c3\u00a9llo" {
				t.Fatalf("header x-echo-text = %q", got)
			}
			bin, err := connect.DecodeBinaryHeader(res.Header().Get("X-Echo-Bin"))
			if err != nil || !bytes.Equal(bin, []byte{0, 1, 0xfe, 0xff}) {
				t.Fatalf("binary header = %v %v", bin, err)
			}
			if got := res.Trailer().Get("X-Echo-Trailer"); got != "done" {
				t.Fatalf("trailer x-echo-trailer = %q (trailers %v)", got, res.Trailer())
			}
		})
	}
}

func TestGet(t *testing.T) {
	for _, opts := range map[string][]connect.ClientOption{
		"proto": {connect.WithHTTPGet()},
		"json":  {connect.WithHTTPGet(), connect.WithProtoJSON()},
	} {
		c := client(t, "/api", opts...)
		res, err := c.Get(context.Background(), connect.NewRequest(&fixturev1.EchoRequest{Text: "cacheable"}))
		if err != nil {
			t.Fatalf("Get: %v", err)
		}
		if res.Msg.HttpMethod != "GET" || res.Msg.Text != "cacheable" {
			t.Fatalf("Get answered %v", res.Msg)
		}
	}
}

func TestServerStream(t *testing.T) {
	for _, v := range variants() {
		t.Run(v.name, func(t *testing.T) {
			c := client(t, "/api", v.opts...)
			stream, err := c.Count(context.Background(), connect.NewRequest(&fixturev1.CountRequest{Count: 3}))
			if err != nil {
				t.Fatalf("Count: %v", err)
			}
			var got []int32
			for stream.Receive() {
				got = append(got, stream.Msg().Number)
			}
			if err := stream.Err(); err != nil {
				t.Fatalf("stream error: %v", err)
			}
			if len(got) != 3 || got[0] != 1 || got[2] != 3 {
				t.Fatalf("numbers = %v", got)
			}
			if stream.ResponseHeader().Get("X-Count") != "3" {
				t.Fatalf("headers = %v", stream.ResponseHeader())
			}
			if stream.ResponseTrailer().Get("X-Total") != "3" {
				t.Fatalf("trailers = %v", stream.ResponseTrailer())
			}
		})
	}
}

func TestServerStreamError(t *testing.T) {
	for _, v := range variants() {
		t.Run(v.name, func(t *testing.T) {
			c := client(t, "/api", v.opts...)
			stream, err := c.Count(context.Background(), connect.NewRequest(&fixturev1.CountRequest{
				Count: 2, FailCode: "resource_exhausted", FailMessage: "out of numbers",
			}))
			if err != nil {
				t.Fatalf("Count: %v", err)
			}
			n := 0
			for stream.Receive() {
				n++
			}
			if n != 2 {
				t.Fatalf("got %d messages before the error, want 2", n)
			}
			assertCode(t, stream.Err(), connect.CodeResourceExhausted, "out of numbers")
			var ce *connect.Error
			errors.As(stream.Err(), &ce)
			if len(ce.Details()) != 1 {
				t.Fatalf("details = %d, want 1", len(ce.Details()))
			}
			detail, err := ce.Details()[0].Value()
			if err != nil {
				t.Fatalf("detail: %v", err)
			}
			if info, ok := detail.(*fixturev1.ErrorInfo); !ok || info.Reason != "COUNT_FAILED" {
				t.Fatalf("detail = %v", detail)
			}

			// An error before the first message.
			stream, err = c.Count(context.Background(), connect.NewRequest(&fixturev1.CountRequest{Count: 2, FailCode: "early"}))
			if err != nil {
				t.Fatalf("Count: %v", err)
			}
			if stream.Receive() {
				t.Fatalf("expected no message")
			}
			assertCode(t, stream.Err(), connect.CodeFailedPrecondition, "failed before the first message")
		})
	}
}

func TestErrors(t *testing.T) {
	for _, v := range variants() {
		t.Run(v.name, func(t *testing.T) {
			c := client(t, "/api", v.opts...)
			_, err := c.Fail(context.Background(), connect.NewRequest(&fixturev1.FailRequest{
				Code: "not_found", Message: "no such thing ✓", WithDetail: true,
			}))
			assertCode(t, err, connect.CodeNotFound, "no such thing ✓")
			var ce *connect.Error
			errors.As(err, &ce)
			if ce.Meta().Get("X-Error-Meta") != "meta-value" {
				t.Fatalf("error metadata = %v", ce.Meta())
			}
			if len(ce.Details()) != 1 {
				t.Fatalf("details = %v", ce.Details())
			}
			detail, err := ce.Details()[0].Value()
			if err != nil {
				t.Fatalf("detail: %v", err)
			}
			if info, ok := detail.(*fixturev1.ErrorInfo); !ok || info.Reason != "TEST_REASON" {
				t.Fatalf("detail = %v", detail)
			}

			cases := map[string]struct {
				code    connect.Code
				message string
			}{
				"laravel-validation":     {connect.CodeInvalidArgument, "name: The name field is required.; email: The email field must be a valid email address."},
				"laravel-model":          {connect.CodeNotFound, "No query results for model [App\\Models\\User] 7"},
				"laravel-authentication": {connect.CodeUnauthenticated, "Unauthenticated."},
				"laravel-authorization":  {connect.CodePermissionDenied, "Not your post."},
				"http-404":               {connect.CodeUnimplemented, "Not Found"},
				"http-503":               {connect.CodeUnavailable, "Down for maintenance."},
				"runtime":                {connect.CodeInternal, "internal error"},
			}
			for name, want := range cases {
				_, err := c.Fail(context.Background(), connect.NewRequest(&fixturev1.FailRequest{Code: name}))
				assertCode(t, err, want.code, want.message)
			}
		})
	}
}

func TestMiddlewareErrors(t *testing.T) {
	for _, v := range variants() {
		t.Run(v.name, func(t *testing.T) {
			c := client(t, "/secure", v.opts...)
			_, err := c.Echo(context.Background(), connect.NewRequest(&fixturev1.EchoRequest{Text: "x"}))
			assertCode(t, err, connect.CodeUnauthenticated, "Unauthenticated.")

			req := connect.NewRequest(&fixturev1.EchoRequest{Text: "x"})
			req.Header().Set("X-Test-User", "ana")
			res, err := c.Echo(context.Background(), req)
			if err != nil {
				t.Fatalf("Echo with user: %v", err)
			}
			if res.Msg.User != "ana" {
				t.Fatalf("user = %q", res.Msg.User)
			}

			stream, err := c.Count(context.Background(), connect.NewRequest(&fixturev1.CountRequest{Count: 1}))
			if err != nil {
				t.Fatalf("Count: %v", err)
			}
			for stream.Receive() {
				t.Fatalf("expected no message")
			}
			assertCode(t, stream.Err(), connect.CodeUnauthenticated, "Unauthenticated.")
		})
	}
}

func TestThrottle(t *testing.T) {
	c := client(t, "/limited")
	var last error
	for i := 0; i < 4; i++ {
		_, last = c.Echo(context.Background(), connect.NewRequest(&fixturev1.EchoRequest{Text: "x"}))
	}
	assertCode(t, last, connect.CodeResourceExhausted, "Too Many Attempts.")
}

func TestGzip(t *testing.T) {
	big := strings.Repeat("compress me ", 500)
	for _, v := range variants() {
		t.Run(v.name, func(t *testing.T) {
			opts := append([]connect.ClientOption{connect.WithSendGzip()}, v.opts...)
			c := client(t, "/api", opts...)
			res, err := c.Echo(context.Background(), connect.NewRequest(&fixturev1.EchoRequest{Text: big}))
			if err != nil {
				t.Fatalf("Echo: %v", err)
			}
			if res.Msg.Text != big {
				t.Fatalf("text came back wrong (%d bytes)", len(res.Msg.Text))
			}
			stream, err := c.Count(context.Background(), connect.NewRequest(&fixturev1.CountRequest{Count: 2}))
			if err != nil {
				t.Fatalf("Count: %v", err)
			}
			n := 0
			for stream.Receive() {
				n++
			}
			if stream.Err() != nil || n != 2 {
				t.Fatalf("stream: %d messages, %v", n, stream.Err())
			}
		})
	}

	// The server compresses big unary responses when the client accepts gzip.
	req, _ := http.NewRequest(http.MethodPost, phpBaseURL+"/api/fixture.v1.EchoService/Echo", strings.NewReader(`{"text":"`+big+`"}`))
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept-Encoding", "gzip")
	resp, err := (&http.Transport{DisableCompression: true}).RoundTrip(req)
	if err != nil {
		t.Fatalf("raw request: %v", err)
	}
	defer resp.Body.Close()
	if resp.Header.Get("Content-Encoding") != "gzip" {
		t.Fatalf("response not compressed: %v", resp.Header)
	}
	zr, err := gzip.NewReader(resp.Body)
	if err != nil {
		t.Fatalf("gzip: %v", err)
	}
	raw, _ := io.ReadAll(zr)
	if !strings.Contains(string(raw), "compress me") {
		t.Fatalf("decompressed body = %q", raw[:50])
	}
}

func TestGzipBomb(t *testing.T) {
	// 4 MiB of zeros compress to a few KiB; the server's decompressed limit is 1 MiB.
	var buf bytes.Buffer
	zw := gzip.NewWriter(&buf)
	_, _ = zw.Write(append([]byte{0x0a, 0x80, 0x80, 0x80, 0x02}, make([]byte, 4<<20)...))
	_ = zw.Close()
	req, _ := http.NewRequest(http.MethodPost, phpBaseURL+"/api/fixture.v1.EchoService/Echo", &buf)
	req.Header.Set("Content-Type", "application/proto")
	req.Header.Set("Content-Encoding", "gzip")
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatalf("request: %v", err)
	}
	defer resp.Body.Close()
	raw, _ := io.ReadAll(resp.Body)
	if resp.StatusCode != 429 || !strings.Contains(string(raw), "resource_exhausted") {
		t.Fatalf("status %d, body %s", resp.StatusCode, raw)
	}
}

func TestTimeouts(t *testing.T) {
	for _, v := range variants() {
		t.Run(v.name, func(t *testing.T) {
			c := client(t, "/api", v.opts...)
			ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
			defer cancel()
			res, err := c.Echo(ctx, connect.NewRequest(&fixturev1.EchoRequest{Text: "t"}))
			if err != nil {
				t.Fatalf("Echo: %v", err)
			}
			if res.Msg.TimeoutMs < 15000 || res.Msg.TimeoutMs > 20000 {
				t.Fatalf("server saw timeout %d ms, want about 20000", res.Msg.TimeoutMs)
			}

			ctx2, cancel2 := context.WithTimeout(context.Background(), 300*time.Millisecond)
			defer cancel2()
			_, err = c.Echo(ctx2, connect.NewRequest(&fixturev1.EchoRequest{Text: "slow", DelayMs: 1200}))
			assertCode(t, err, connect.CodeDeadlineExceeded, "")
			// php -S on Windows serves one request at a time: let the slow one finish.
			time.Sleep(1200 * time.Millisecond)
		})
	}
}

func TestUnsupported(t *testing.T) {
	c := client(t, "/api")
	stream := c.Collect(context.Background())
	_ = stream.Send(&fixturev1.EchoRequest{Text: "a"})
	_, err := stream.CloseAndReceive()
	assertCode(t, err, connect.CodeUnimplemented, "")

	// Wrong content type: HTTP 415, as connect-go answers.
	req, _ := http.NewRequest(http.MethodPost, phpBaseURL+"/api/fixture.v1.EchoService/Echo", strings.NewReader("x"))
	req.Header.Set("Content-Type", "text/plain")
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatalf("request: %v", err)
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusUnsupportedMediaType {
		t.Fatalf("status = %d, want 415", resp.StatusCode)
	}
}

func assertCode(t *testing.T, err error, code connect.Code, message string) {
	t.Helper()
	if err == nil {
		t.Fatalf("expected %v error, got none", code)
	}
	if got := connect.CodeOf(err); got != code {
		t.Fatalf("code = %v, want %v (%v)", got, code, err)
	}
	var ce *connect.Error
	if message != "" && (!errors.As(err, &ce) || ce.Message() != message) {
		t.Fatalf("message = %q, want %q", ce.Message(), message)
	}
}
