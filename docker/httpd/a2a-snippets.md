# A2A endpoint: edge configuration

Request path in production:

```
partner ──HTTPS──▶ Caddy (host, /etc/caddy/Caddyfile)
                     console.futurelimo.website
                       /.well-known/agent-card.json ─┐
                       /api/a2a ─────────────────────┼─▶ localhost:8000  httpd (NGINX) ─▶ application (Laravel/Octane)
                       everything else ──────────────┘─▶ localhost:4200  console (Ember SPA)
```

Laravel sets the agent card's `Content-Type: application/json`, `Access-Control-Allow-Origin: *` and
`Cache-Control`. `/api/a2a` has a per-partner limit of 30 requests/min (`RateLimiter::for('a2a')` in
`RouteServiceProvider`). The edge snippets below add a per-IP limit in front of it.

## 1. Caddy (live edge): `console.futurelimo.website` block

Without these routes the console SPA answers both paths with `index.html`.

```caddy
console.futurelimo.website {
    import security_headers

    # A2A: agent card + JSON-RPC endpoint go to the API (httpd → application), not the SPA.
    handle /.well-known/agent-card.json {
        reverse_proxy localhost:8000
    }
    handle /api/a2a {
        reverse_proxy localhost:8000
    }

    handle {
        reverse_proxy localhost:4200
    }
}
```

The MCP server (`POST /mcp`, `McpController`) sits next to the A2A routes in the same block. `?key=` is moved
into a header so it does not land in the httpd access log, and OAuth discovery gets a 404 instead of the SPA:

```caddy
    handle /mcp {
        route {
            @querykey query key=*
            request_header @querykey X-A2A-API-Key {http.request.uri.query.key}
            uri query -key
            reverse_proxy localhost:8000
        }
    }
    handle /.well-known/oauth-* {
        respond 404
    }
```

Apply: `sudo cp /etc/caddy/Caddyfile /etc/caddy/Caddyfile.bak-$(date +%F)` → edit →
`caddy validate --config /etc/caddy/Caddyfile` → `sudo systemctl reload caddy`.
Stock Caddy has no rate-limit directive, so Caddy relies on Laravel's limit (or the httpd snippet below).

## 2. NGINX (`docker/httpd/vhost.conf`): per-IP limit + agent card headers

`vhost.conf` is included in the `http {}` context, so the zone can be declared at the top of the file.
Caddy sets `X-Forwarded-For` already; `real_ip` makes the limit key the partner's IP instead of Caddy's.

```nginx
# top of vhost.conf (http context)
limit_req_zone $binary_remote_addr zone=a2a:10m rate=30r/m;
limit_req_status 429;

server {
  # ... existing settings ...
  set_real_ip_from 172.16.0.0/12;   # docker bridge (Caddy reaches httpd via docker-proxy)
  set_real_ip_from 127.0.0.1;
  real_ip_header X-Forwarded-For;

  location = /api/a2a {
    limit_req zone=a2a burst=10 nodelay;
    client_max_body_size 64k;
    set $app_upstream http://${NGINX_APPLICATION_HOSTNAME}:8000;
    proxy_set_header Host              $host;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $http_x_forwarded_proto;
    proxy_pass $app_upstream;
  }

  location = /.well-known/agent-card.json {
    if ($request_method = OPTIONS) {
      add_header Access-Control-Allow-Origin  "*";
      add_header Access-Control-Allow-Methods "GET, OPTIONS";
      add_header Access-Control-Max-Age       86400;
      return 204;
    }
    set $app_upstream http://${NGINX_APPLICATION_HOSTNAME}:8000;
    proxy_set_header Host $host;
    proxy_pass $app_upstream;   # Laravel sets Content-Type, CORS and Cache-Control
  }

  location / { ... unchanged ... }
}
```

The httpd image bakes `vhost.conf` in, so applying this means rebuilding `httpd` (or hot-patching it
plus `nginx -s reload`). Keep the `resolver` lines (see the stale-upstream fix).

## 3. NGINX as the TLS edge (if Caddy is ever replaced)

```nginx
limit_req_zone $binary_remote_addr zone=a2a:10m rate=30r/m;

server {
  listen 443 ssl http2;
  server_name console.futurelimo.website;
  # ssl_certificate ... ;

  location = /.well-known/agent-card.json {
    proxy_pass http://127.0.0.1:8000;
    proxy_set_header Host $host;
    # Laravel already sends these; uncomment to serve a static file instead of proxying:
    # default_type application/json;
    # add_header Access-Control-Allow-Origin "*" always;
    # add_header Cache-Control "public, max-age=300" always;
  }

  location = /api/a2a {
    limit_req zone=a2a burst=10 nodelay;
    limit_req_status 429;
    client_max_body_size 64k;
    proxy_pass http://127.0.0.1:8000;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto https;
  }

  location / {
    proxy_pass http://127.0.0.1:4200;
    proxy_set_header Host $host;
  }
}
```

## Verify

`scripts/test_a2a.sh` (sandbox key from `api/.env`) checks the card headers, 401s, SendMessage,
GetTask, CancelTask and the JSON-RPC errors. Use `BASE=http://127.0.0.1:8000` to bypass Caddy.
