package main

import (
	"bufio"
	"crypto/hmac"
	"crypto/sha1"
	"crypto/sha256"
	"encoding/base64"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"regexp"
	"strings"
	"sync"
	"time"
)

// iLykChat Lightweight Go WebSocket Push Gateway (Zero External Dependencies)
// Handles thousands of concurrent WebSocket connections with <15MB RAM and 0 PHP worker usage.

type jwtPayload struct {
	UID int64 `json:"uid"`
	Exp int64 `json:"exp"`
}

type pushPreview struct {
	Title    string `json:"title,omitempty"`
	Body     string `json:"body,omitempty"`
	SenderID int64  `json:"sender_id,omitempty"`
	ChatType string `json:"chat_type,omitempty"`
	ChatID   int64  `json:"chat_id,omitempty"`
}

type notifyReq struct {
	All   bool         `json:"all,omitempty"`
	UIDs  []int64      `json:"uids,omitempty"`
	Types string       `json:"types,omitempty"`
	Push  *pushPreview `json:"push,omitempty"`
}

type wsEvent struct {
	Event string       `json:"event"`
	T     int64        `json:"t"`
	Chats bool         `json:"chats,omitempty"`
	Reqs  bool         `json:"reqs,omitempty"`
	Ginv  bool         `json:"ginv,omitempty"`
	Push  *pushPreview `json:"push,omitempty"`
}

type client struct {
	uid   int64
	conn  net.Conn
	send  chan []byte
	close chan struct{}
	once  sync.Once
}

func (c *client) shutdown() {
	c.once.Do(func() {
		close(c.close)
		_ = c.conn.Close()
	})
}

type hub struct {
	mu      sync.RWMutex
	clients map[int64]map[*client]struct{}
}

func newHub() *hub {
	return &hub{clients: make(map[int64]map[*client]struct{})}
}

func (h *hub) add(c *client) {
	h.mu.Lock()
	defer h.mu.Unlock()
	if h.clients[c.uid] == nil {
		h.clients[c.uid] = make(map[*client]struct{})
	}
	h.clients[c.uid][c] = struct{}{}
}

func (h *hub) remove(c *client) {
	h.mu.Lock()
	defer h.mu.Unlock()
	if m, ok := h.clients[c.uid]; ok {
		delete(m, c)
		if len(m) == 0 {
			delete(h.clients, c.uid)
		}
	}
}

func (h *hub) count() (users int, conns int) {
	h.mu.RLock()
	defer h.mu.RUnlock()
	users = len(h.clients)
	for _, m := range h.clients {
		conns += len(m)
	}
	return
}

func (h *hub) dispatch(req notifyReq) int {
	types := req.Types
	if types == "" {
		types = "c"
	}
	ev := wsEvent{
		Event: "sync",
		T:     time.Now().Unix(),
		Chats: strings.Contains(types, "c"),
		Reqs:  strings.Contains(types, "r"),
		Ginv:  strings.Contains(types, "g"),
		Push:  req.Push,
	}
	payload, _ := json.Marshal(ev)

	h.mu.RLock()
	var targets []*client
	if req.All {
		for _, m := range h.clients {
			for c := range m {
				targets = append(targets, c)
			}
		}
	} else {
		for _, uid := range req.UIDs {
			if m, ok := h.clients[uid]; ok {
				for c := range m {
					targets = append(targets, c)
				}
			}
		}
	}
	h.mu.RUnlock()

	delivered := 0
	for _, c := range targets {
		select {
		case c.send <- payload:
			delivered++
		default:
			// Slow consumer: drop & disconnect so memory stays bounded
			c.shutdown()
		}
	}
	return delivered
}

func verifyJWT(token, secret string) (int64, error) {
	parts := strings.Split(strings.TrimSpace(token), ".")
	if len(parts) != 3 {
		return 0, errors.New("invalid jwt format")
	}
	mac := hmac.New(sha256.New, []byte(secret))
	mac.Write([]byte(parts[0] + "." + parts[1]))
	expected := base64.RawURLEncoding.EncodeToString(mac.Sum(nil))
	if !hmac.Equal([]byte(expected), []byte(parts[2])) {
		return 0, errors.New("invalid jwt signature")
	}
	raw, err := base64.RawURLEncoding.DecodeString(parts[1])
	if err != nil {
		return 0, err
	}
	var p jwtPayload
	if err := json.Unmarshal(raw, &p); err != nil {
		return 0, err
	}
	if p.UID <= 0 {
		return 0, errors.New("missing uid")
	}
	if p.Exp > 0 && p.Exp < time.Now().Unix() {
		return 0, errors.New("jwt expired")
	}
	return p.UID, nil
}

func loadSecretFromConfig(path string) string {
	b, err := os.ReadFile(path)
	if err != nil {
		return ""
	}
	re := regexp.MustCompile(`'jwt_secret'\s*=>\s*'([^']+)'`)
	m := re.FindSubmatch(b)
	if len(m) == 2 {
		return string(m[1])
	}
	return ""
}

func internalToken(jwtSecret string) string {
	sum := sha256.Sum256([]byte("ws-internal|" + jwtSecret))
	return hex.EncodeToString(sum[:])
}

// RFC 6455 minimal server-side WebSocket framing (text/ping/pong/close)
func writeWSFrame(w io.Writer, opcode byte, payload []byte) error {
	var hdr [10]byte
	hdr[0] = 0x80 | (opcode & 0x0F)
	n := len(payload)
	hlen := 2
	switch {
	case n < 126:
		hdr[1] = byte(n)
	case n <= 65535:
		hdr[1] = 126
		binary.BigEndian.PutUint16(hdr[2:4], uint16(n))
		hlen = 4
	default:
		hdr[1] = 127
		binary.BigEndian.PutUint64(hdr[2:10], uint64(n))
		hlen = 10
	}
	if _, err := w.Write(hdr[:hlen]); err != nil {
		return err
	}
	if n > 0 {
		if _, err := w.Write(payload); err != nil {
			return err
		}
	}
	return nil
}

func readWSFrame(r *bufio.Reader) (byte, []byte, error) {
	b1, err := r.ReadByte()
	if err != nil {
		return 0, nil, err
	}
	b2, err := r.ReadByte()
	if err != nil {
		return 0, nil, err
	}
	opcode := b1 & 0x0F
	masked := (b2 & 0x80) != 0
	plen := uint64(b2 & 0x7F)
	if plen == 126 {
		var ext [2]byte
		if _, err := io.ReadFull(r, ext[:]); err != nil {
			return 0, nil, err
		}
		plen = uint64(binary.BigEndian.Uint16(ext[:]))
	} else if plen == 127 {
		var ext [8]byte
		if _, err := io.ReadFull(r, ext[:]); err != nil {
			return 0, nil, err
		}
		plen = binary.BigEndian.Uint64(ext[:])
	}
	if plen > 65536 {
		return 0, nil, errors.New("frame too large")
	}
	var maskKey [4]byte
	if masked {
		if _, err := io.ReadFull(r, maskKey[:]); err != nil {
			return 0, nil, err
		}
	}
	data := make([]byte, plen)
	if plen > 0 {
		if _, err := io.ReadFull(r, data); err != nil {
			return 0, nil, err
		}
		if masked {
			for i := uint64(0); i < plen; i++ {
				data[i] ^= maskKey[i%4]
			}
		}
	}
	return opcode, data, nil
}

func upgradeWS(w http.ResponseWriter, r *http.Request) (net.Conn, *bufio.ReadWriter, error) {
	if !strings.EqualFold(r.Header.Get("Upgrade"), "websocket") {
		http.Error(w, "Upgrade required", http.StatusUpgradeRequired)
		return nil, nil, errors.New("not websocket")
	}
	key := strings.TrimSpace(r.Header.Get("Sec-WebSocket-Key"))
	if key == "" {
		http.Error(w, "Bad Request", http.StatusBadRequest)
		return nil, nil, errors.New("missing key")
	}
	hj, ok := w.(http.Hijacker)
	if !ok {
		http.Error(w, "Hijacking unsupported", http.StatusInternalServerError)
		return nil, nil, errors.New("no hijack")
	}
	conn, rw, err := hj.Hijack()
	if err != nil {
		return nil, nil, err
	}
	h := sha1.New()
	h.Write([]byte(key + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11"))
	accept := base64.StdEncoding.EncodeToString(h.Sum(nil))
	resp := "HTTP/1.1 101 Switching Protocols\r\n" +
		"Upgrade: websocket\r\n" +
		"Connection: Upgrade\r\n" +
		"Sec-WebSocket-Accept: " + accept + "\r\n\r\n"
	if _, err := rw.WriteString(resp); err != nil {
		_ = conn.Close()
		return nil, nil, err
	}
	if err := rw.Flush(); err != nil {
		_ = conn.Close()
		return nil, nil, err
	}
	return conn, rw, nil
}

func main() {
	listenAddr := flag.String("listen", "127.0.0.1:18080", "HTTP/WebSocket listen address")
	configPath := flag.String("config", "", "Path to PHP data/config.php to auto-load jwt_secret")
	secretFlag := flag.String("secret", "", "JWT secret (overrides env JWT_SECRET and config)")
	flag.Parse()

	secret := strings.TrimSpace(*secretFlag)
	if secret == "" {
		secret = strings.TrimSpace(os.Getenv("JWT_SECRET"))
	}
	if secret == "" && *configPath != "" {
		secret = loadSecretFromConfig(*configPath)
	}
	if secret == "" {
		log.Fatal("JWT secret is required (pass -config, -secret, or JWT_SECRET env)")
	}
	intTok := internalToken(secret)
	h := newHub()

	mux := http.NewServeMux()

	mux.HandleFunc("/health", func(w http.ResponseWriter, r *http.Request) {
		users, conns := h.count()
		w.Header().Set("Content-Type", "application/json")
		w.Header().Set("Access-Control-Allow-Origin", "*")
		_, _ = fmt.Fprintf(w, `{"ok":true,"online_users":%d,"connections":%d,"ts":%d}`, users, conns, time.Now().Unix())
	})

	// Internal notify endpoint called by PHP notify_users() / notify_all()
	mux.HandleFunc("/notify", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost {
			http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
			return
		}
		if !hmac.Equal([]byte(r.Header.Get("X-Internal-Token")), []byte(intTok)) {
			http.Error(w, "forbidden", http.StatusForbidden)
			return
		}
		var req notifyReq
		if err := json.NewDecoder(io.LimitReader(r.Body, 1<<20)).Decode(&req); err != nil {
			http.Error(w, "bad json", http.StatusBadRequest)
			return
		}
		n := h.dispatch(req)
		w.Header().Set("Content-Type", "application/json")
		_, _ = fmt.Fprintf(w, `{"ok":true,"delivered":%d}`, n)
	})

	// Client WebSocket endpoint: /ws?token=<JWT> (or Authorization: Bearer <JWT>)
	mux.HandleFunc("/ws", func(w http.ResponseWriter, r *http.Request) {
		tok := strings.TrimSpace(r.URL.Query().Get("token"))
		if tok == "" {
			auth := r.Header.Get("Authorization")
			if strings.HasPrefix(strings.ToLower(auth), "bearer ") {
				tok = strings.TrimSpace(auth[7:])
			}
		}
		uid, err := verifyJWT(tok, secret)
		if err != nil {
			http.Error(w, "unauthorized", http.StatusUnauthorized)
			return
		}
		conn, rw, err := upgradeWS(w, r)
		if err != nil {
			return
		}
		c := &client{
			uid:   uid,
			conn:  conn,
			send:  make(chan []byte, 32),
			close: make(chan struct{}),
		}
		h.add(c)
		defer func() {
			h.remove(c)
			c.shutdown()
		}()

		// Send hello event immediately
		hello, _ := json.Marshal(wsEvent{Event: "connected", T: time.Now().Unix()})
		_ = writeWSFrame(conn, 0x1, hello)

		// Writer goroutine (events + 45s keepalive ping)
		go func() {
			ticker := time.NewTicker(45 * time.Second)
			defer ticker.Stop()
			for {
				select {
				case msg := <-c.send:
					_ = conn.SetWriteDeadline(time.Now().Add(10 * time.Second))
					if err := writeWSFrame(conn, 0x1, msg); err != nil {
						c.shutdown()
						return
					}
				case <-ticker.C:
					_ = conn.SetWriteDeadline(time.Now().Add(10 * time.Second))
					if err := writeWSFrame(conn, 0x9, []byte("ping")); err != nil {
						c.shutdown()
						return
					}
				case <-c.close:
					return
				}
			}
		}()

		// Reader loop
		for {
			_ = conn.SetReadDeadline(time.Now().Add(110 * time.Second))
			op, data, err := readWSFrame(rw.Reader)
			if err != nil {
				return
			}
			switch op {
			case 0x8: // close
				return
			case 0x9: // ping -> pong
				_ = conn.SetWriteDeadline(time.Now().Add(5 * time.Second))
				_ = writeWSFrame(conn, 0xA, data)
			case 0x1: // client text heartbeat "ping" -> {"event":"pong"}
				if strings.TrimSpace(string(data)) == "ping" {
					pong, _ := json.Marshal(wsEvent{Event: "pong", T: time.Now().Unix()})
					select {
					case c.send <- pong:
					default:
					}
				}
			}
		}
	})

	srv := &http.Server{
		Addr:              *listenAddr,
		Handler:           mux,
		ReadHeaderTimeout: 10 * time.Second,
	}
	log.Printf("[iLykChat-WS] listening on %s", *listenAddr)
	if err := srv.ListenAndServe(); err != nil {
		log.Fatal(err)
	}
}
