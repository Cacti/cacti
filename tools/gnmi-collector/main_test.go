package main

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"testing"
	"time"

	gnmipb "github.com/openconfig/gnmi/proto/gnmi"
)

func TestBuildSubscribeRequestAndNormalize(t *testing.T) {
	req := BuildSubscribeRequest([]string{"/interfaces/interface/state/counters/in-octets"}, 30*time.Second)
	sub := req.GetSubscribe()
	if sub == nil || len(sub.GetSubscription()) != 1 {
		t.Fatalf("expected 1 subscription, got %#v", sub)
	}
	if sub.GetSubscription()[0].GetSampleInterval() != uint64(30*time.Second) {
		t.Fatalf("unexpected sample interval: %d", sub.GetSubscription()[0].GetSampleInterval())
	}

	notif := &gnmipb.Notification{
		Timestamp: time.Date(2026, 12, 19, 14, 0, 0, 0, time.UTC).UnixNano(),
		Prefix:    parsePath("/interfaces/interface/state/counters"),
		Update: []*gnmipb.Update{
			{
				Path: parsePath("/in-octets"),
				Val:  &gnmipb.TypedValue{Value: &gnmipb.TypedValue_UintVal{UintVal: 987654}},
			},
			{
				Path: parsePath("/unmapped"),
				Val:  &gnmipb.TypedValue{Value: &gnmipb.TypedValue_UintVal{UintVal: 1}},
			},
		},
	}

	samples := NormalizeNotification(notif, map[string]int{
		"/interfaces/interface/state/counters/in-octets": 42,
	}, "traffic_in")

	if len(samples) != 1 {
		t.Fatalf("expected 1 sample, got %d", len(samples))
	}
	if samples[0].LocalDataID != 42 || samples[0].RRDName != "traffic_in" || samples[0].Output != "987654" {
		t.Fatalf("unexpected sample: %#v", samples[0])
	}
}

func TestFlushBatchSignsAndDelivers(t *testing.T) {
	var gotSig string
	var gotBody []byte

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotSig = r.Header.Get("X-Cacti-Signature-256")
		gotBody, _ = io.ReadAll(r.Body)
		w.WriteHeader(http.StatusAccepted)
	}))
	defer srv.Close()

	secret := "gnmi-hmac-secret"
	err := FlushBatch(context.Background(), srv.Client(), srv.URL, secret, []Sample{
		{LocalDataID: 42, RRDName: "traffic_in", Time: "2026-12-19 14:00:00", Output: "987654"},
	})
	if err != nil {
		t.Fatalf("FlushBatch failed: %v", err)
	}

	mac := hmac.New(sha256.New, []byte(secret))
	_, _ = mac.Write(gotBody)
	wantSig := "sha256=" + hex.EncodeToString(mac.Sum(nil))
	if gotSig != wantSig {
		t.Fatalf("signature mismatch: got %q want %q", gotSig, wantSig)
	}

	var decoded struct {
		Samples []Sample `json:"samples"`
	}
	if err := json.Unmarshal(gotBody, &decoded); err != nil {
		t.Fatalf("invalid json body: %v", err)
	}
	if len(decoded.Samples) != 1 || decoded.Samples[0].LocalDataID != 42 {
		t.Fatalf("unexpected decoded payload: %#v", decoded)
	}
}

func TestSubscriptionMinimumInterval(t *testing.T) {
	paths := []string{"/system/state/uptime"}
	for _, interval := range []time.Duration{-time.Second, 0, time.Second - time.Nanosecond} {
		if BuildSubscribeRequest(paths, interval) != nil {
			t.Errorf("accepted sample interval %s", interval)
		}
	}
	subs := BuildSubscribeRequest(paths, time.Second).GetSubscribe().GetSubscription()
	if len(subs) != 1 || subs[0].GetSampleInterval() != uint64(time.Second) {
		t.Fatalf("expected one-second subscription, got %v", subs)
	}
}

func TestSubscriptionRejectsAmbiguousPath(t *testing.T) {
	for _, path := range []string{"/in-octets,/out-octets", "/interface[name=*]", "/interface[name=eth0", "/"} {
		req := BuildSubscribeRequest([]string{path}, time.Second)
		if len(req.GetSubscribe().GetSubscription()) != 0 {
			t.Errorf("accepted %q as a single path", path)
		}
	}
}

func TestInterfaceKeysIdentifySeparateSeries(t *testing.T) {
	const path = "/interfaces/interface[name=Ethernet1/1]/state/in-octets"
	req := BuildSubscribeRequest([]string{path}, time.Second)
	subs := req.GetSubscribe().GetSubscription()
	if len(subs) != 1 || len(subs[0].GetPath().GetElem()) != 4 {
		t.Fatalf("unexpected subscription for %q: %v", path, subs)
	}
	elem := subs[0].GetPath().GetElem()[1]
	if elem.Name != "interface" || elem.Key["name"] != "Ethernet1/1" {
		t.Fatalf("missing interface key: %v", elem)
	}
}

func TestNotificationKeepsInterfaceKeys(t *testing.T) {
	counter := func(name string, value uint64) *gnmipb.Update {
		return &gnmipb.Update{
			Path: &gnmipb.Path{Elem: []*gnmipb.PathElem{
				{Name: "interface", Key: map[string]string{"name": name}},
				{Name: "state"}, {Name: "in-octets"},
			}},
			Val: &gnmipb.TypedValue{Value: &gnmipb.TypedValue_UintVal{UintVal: value}},
		}
	}
	n := &gnmipb.Notification{
		Prefix: parsePath("/interfaces"),
		Update: []*gnmipb.Update{counter("Ethernet1/1", 100), counter("Ethernet1/2", 200)},
	}
	mapping := map[string]int{"/interfaces/interface[name=Ethernet1/1]/state/in-octets": 42}
	assertOne := func() {
		t.Helper()
		got := NormalizeNotification(n, mapping, "traffic_in")
		if len(got) != 1 || got[0].LocalDataID != 42 || got[0].Output != "100" {
			t.Errorf("wrong interface selected: %#v", got)
		}
	}
	assertOne()
	if got := NormalizeNotification(n, map[string]int{"/interfaces/interface/state/in-octets": 42}, "traffic_in"); len(got) != 0 {
		t.Errorf("unkeyed mapping combined interfaces: %#v", got)
	}

	// Some targets return the list key in the shared notification prefix.
	n.Prefix.Elem = append(n.Prefix.Elem, n.Update[0].Path.Elem[0])
	n.Update = n.Update[:1]
	n.Update[0].Path.Elem = n.Update[0].Path.Elem[1:]
	assertOne()
}
