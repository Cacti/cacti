package main

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"os/signal"
	"regexp"
	"strings"
	"syscall"
	"time"

	gnmipb "github.com/openconfig/gnmi/proto/gnmi"
	"google.golang.org/grpc"
	"google.golang.org/grpc/credentials/insecure"
)

// Sample matches Cacti's telemetry_ingest_samples() input schema.
type Sample struct {
	LocalDataID int    `json:"local_data_id"`
	RRDName     string `json:"rrd_name"`
	Time        string `json:"time"`
	Output      string `json:"output"`
}

// BuildSubscribeRequest returns nil for intervals shorter than one second.
// poller_output stores only one value per series per second.
func BuildSubscribeRequest(paths []string, sampleInterval time.Duration) *gnmipb.SubscribeRequest {
	if sampleInterval < time.Second {
		return nil
	}
	subs := make([]*gnmipb.Subscription, 0, len(paths))
	for _, raw := range paths {
		path := parsePath(strings.TrimSpace(raw))
		if path == nil {
			continue
		}
		subs = append(subs, &gnmipb.Subscription{
			Path:           path,
			Mode:           gnmipb.SubscriptionMode_SAMPLE,
			SampleInterval: uint64(sampleInterval.Nanoseconds()),
		})
	}
	return &gnmipb.SubscribeRequest{
		Request: &gnmipb.SubscribeRequest_Subscribe{
			Subscribe: &gnmipb.SubscriptionList{
				Subscription: subs,
				Mode:         gnmipb.SubscriptionList_STREAM,
			},
		},
	}
}

// Each element can select one exact list key. A slash in the key value
// belongs to the interface name, not to the next path element.
var pathElement = regexp.MustCompile(`^/([a-zA-Z0-9_.:-]+)(?:\[([a-zA-Z0-9_.:-]+)=([^\[\],*\\]+)\])?`)

func parsePath(raw string) *gnmipb.Path {
	raw = "/" + strings.TrimPrefix(raw, "/")
	path := &gnmipb.Path{}
	for raw != "" {
		match := pathElement.FindStringSubmatch(raw)
		if match == nil {
			return nil
		}
		elem := &gnmipb.PathElem{Name: match[1]}
		if match[2] != "" {
			elem.Key = map[string]string{match[2]: match[3]}
		}
		path.Elem = append(path.Elem, elem)
		raw = raw[len(match[0]):]
	}
	return path
}

func formatPath(paths ...*gnmipb.Path) string {
	var result strings.Builder
	for _, path := range paths {
		for _, elem := range path.GetElem() {
			if elem.GetName() == "" || strings.ContainsAny(elem.GetName(), "/[]") || len(elem.GetKey()) > 1 {
				return ""
			}
			result.WriteString("/" + elem.GetName())
			for key, value := range elem.GetKey() {
				if strings.ContainsAny(key, "=[]") || strings.ContainsAny(value, "[]") {
					return ""
				}
				result.WriteString("[" + key + "=" + value + "]")
			}
		}
	}
	return result.String()
}

// NormalizeNotification converts a gNMI Notification into Cacti poller_output samples.
func NormalizeNotification(n *gnmipb.Notification, pathToLocalData map[string]int, rrdName string) []Sample {
	if n == nil {
		return nil
	}
	ts := time.Unix(0, n.GetTimestamp()).UTC().Format("2006-01-02 15:04:05")
	var out []Sample

	for _, upd := range n.GetUpdate() {
		fullPath := formatPath(n.GetPrefix(), upd.GetPath())
		localID, ok := pathToLocalData[fullPath]
		if !ok || localID <= 0 {
			continue
		}
		valStr, ok := typedValueString(upd.GetVal())
		if !ok {
			continue
		}
		out = append(out, Sample{
			LocalDataID: localID,
			RRDName:     rrdName,
			Time:        ts,
			Output:      valStr,
		})
	}
	return out
}

func typedValueString(v *gnmipb.TypedValue) (string, bool) {
	if v == nil {
		return "", false
	}
	switch val := v.GetValue().(type) {
	case *gnmipb.TypedValue_IntVal:
		return fmt.Sprintf("%d", val.IntVal), true
	case *gnmipb.TypedValue_UintVal:
		return fmt.Sprintf("%d", val.UintVal), true
	case *gnmipb.TypedValue_DoubleVal:
		return fmt.Sprintf("%g", val.DoubleVal), true
	case *gnmipb.TypedValue_FloatVal:
		return fmt.Sprintf("%g", val.FloatVal), true
	default:
		return "", false
	}
}

// FlushBatch posts a batch of samples to an operator-provided HTTP endpoint with optional HMAC-SHA256 signing.
func FlushBatch(ctx context.Context, client *http.Client, endpoint, secret string, batch []Sample) error {
	if len(batch) == 0 {
		return nil
	}
	body, err := json.Marshal(map[string]any{"samples": batch})
	if err != nil {
		return err
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, endpoint, bytes.NewReader(body))
	if err != nil {
		return err
	}
	req.Header.Set("Content-Type", "application/json")
	if secret != "" {
		mac := hmac.New(sha256.New, []byte(secret))
		_, _ = mac.Write(body)
		req.Header.Set("X-Cacti-Signature-256", "sha256="+hex.EncodeToString(mac.Sum(nil)))
	}

	resp, err := client.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		msg, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return fmt.Errorf("ingest returned HTTP %d: %s", resp.StatusCode, strings.TrimSpace(string(msg)))
	}
	return nil
}

func main() {
	target := flag.String("target", "", "gNMI target host:port")
	endpoint := flag.String("ingest-url", "", "Operator-provided HTTP endpoint accepting Cacti sample batches")
	secret := flag.String("secret", "", "Optional HMAC-SHA256 shared secret")
	path := flag.String("paths", "", "One gNMI path, e.g. /interfaces/interface[name=eth0]/state/counters/in-octets")
	interval := flag.Duration("interval", 60*time.Second, "gNMI sample interval (minimum 1s)")
	localDataID := flag.Int("local-data-id", 0, "Cacti local_data_id for single-path streaming")
	rrdName := flag.String("rrd-name", "value", "Cacti RRD data source name")
	flag.Parse()

	if *target == "" || *endpoint == "" || *path == "" || *localDataID <= 0 {
		log.Fatal("target, ingest-url, paths, and positive local-data-id are required")
	}

	// poller_output identifies a series by local_data_id and rrd_name.
	// This invocation has one pair, so it must subscribe to one exact path.
	request := BuildSubscribeRequest([]string{*path}, *interval)
	if request == nil {
		log.Fatal("interval must be at least 1s")
	}
	subs := request.GetSubscribe().GetSubscription()
	if len(subs) != 1 {
		log.Fatal("paths must specify one exact gNMI path with at most one key per element")
	}
	pathMap := map[string]int{formatPath(subs[0].GetPath()): *localDataID}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	conn, err := grpc.NewClient(*target, grpc.WithTransportCredentials(insecure.NewCredentials()))
	if err != nil {
		log.Fatalf("grpc dial failed: %v", err)
	}
	defer conn.Close()

	client := gnmipb.NewGNMIClient(conn)
	stream, err := client.Subscribe(ctx)
	if err != nil {
		log.Fatalf("subscribe failed: %v", err)
	}

	if err := stream.Send(request); err != nil {
		log.Fatalf("send subscribe request failed: %v", err)
	}

	httpClient := &http.Client{Timeout: 10 * time.Second}
	for {
		resp, err := stream.Recv()
		if err != nil {
			if ctx.Err() != nil {
				return
			}
			log.Fatalf("stream recv failed: %v", err)
		}
		if upd := resp.GetUpdate(); upd != nil {
			batch := NormalizeNotification(upd, pathMap, *rrdName)
			if err := FlushBatch(ctx, httpClient, *endpoint, *secret, batch); err != nil {
				log.Printf("flush error: %v", err)
			}
		}
	}
}
