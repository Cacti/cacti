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

// BuildSubscribeRequest builds a gNMI STREAM SubscribeRequest for the given XPath/OpenConfig paths.
func BuildSubscribeRequest(paths []string, sampleInterval time.Duration) *gnmipb.SubscribeRequest {
	subs := make([]*gnmipb.Subscription, 0, len(paths))
	for _, raw := range paths {
		trimmed := strings.TrimSpace(raw)
		if trimmed == "" {
			continue
		}
		subs = append(subs, &gnmipb.Subscription{
			Path:           parsePath(trimmed),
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

func parsePath(raw string) *gnmipb.Path {
	parts := strings.Split(strings.TrimPrefix(raw, "/"), "/")
	elems := make([]*gnmipb.PathElem, 0, len(parts))
	for _, p := range parts {
		if p != "" {
			elems = append(elems, &gnmipb.PathElem{Name: p})
		}
	}
	return &gnmipb.Path{Elem: elems}
}

func formatPath(p *gnmipb.Path) string {
	if p == nil {
		return ""
	}
	parts := make([]string, 0, len(p.GetElem()))
	for _, e := range p.GetElem() {
		parts = append(parts, e.GetName())
	}
	return "/" + strings.Join(parts, "/")
}

// NormalizeNotification converts a gNMI Notification into Cacti poller_output samples.
func NormalizeNotification(n *gnmipb.Notification, pathToLocalData map[string]int, rrdName string) []Sample {
	if n == nil {
		return nil
	}
	ts := time.Unix(0, n.GetTimestamp()).UTC().Format("2006-01-02 15:04:05")
	prefix := formatPath(n.GetPrefix())
	var out []Sample

	for _, upd := range n.GetUpdate() {
		fullPath := strings.TrimSuffix(prefix, "/") + formatPath(upd.GetPath())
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

// FlushBatch posts a batch of samples to Cacti's telemetry ingest endpoint with optional HMAC-SHA256 signing.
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
	endpoint := flag.String("ingest-url", "", "Cacti telemetry ingest HTTP URL")
	secret := flag.String("secret", "", "Optional HMAC-SHA256 shared secret")
	pathsCSV := flag.String("paths", "", "Comma-separated gNMI subscription paths")
	interval := flag.Duration("interval", 60*time.Second, "gNMI sample interval")
	localDataID := flag.Int("local-data-id", 0, "Cacti local_data_id for single-path streaming")
	rrdName := flag.String("rrd-name", "value", "Cacti RRD data source name")
	flag.Parse()

	if *target == "" || *endpoint == "" || *pathsCSV == "" || *localDataID <= 0 {
		log.Fatal("target, ingest-url, paths, and positive local-data-id are required")
	}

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

	paths := strings.Split(*pathsCSV, ",")
	if err := stream.Send(BuildSubscribeRequest(paths, *interval)); err != nil {
		log.Fatalf("send subscribe request failed: %v", err)
	}

	pathMap := make(map[string]int, len(paths))
	for _, p := range paths {
		if trimmed := strings.TrimSpace(p); trimmed != "" {
			pathMap[trimmed] = *localDataID
		}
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
