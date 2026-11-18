#!/bin/sh
# Edge nginx start-up hook, mounted by docker-compose.yml as
# /docker-entrypoint.d/15-trusted-proxies.sh (the official nginx image runs
# every executable *.sh there before starting nginx).
#
# Writes the peers whose X-Forwarded-For / X-Forwarded-Proto headers the edge
# trusts, in two formats included by templates/default.conf.template:
#   /etc/nginx/trusted-proxies/real-ip.conf  set_real_ip_from lines
#   /etc/nginx/trusted-proxies/geo.conf      geo entries ($from_trusted_proxy)
#
# Always trusted: private networks (a TLS terminator on the host / docker
# network). Extra peers come from the environment:
#   TRUST_CLOUDFLARE=true      add Cloudflare's published edge ranges (needed
#                              when Cloudflare proxies to this host, otherwise
#                              every visitor shares one rate-limit bucket per
#                              Cloudflare edge IP)
#   TRUSTED_PROXY_CIDRS="..."  any other load balancer / CDN ranges, separated
#                              by spaces or commas
# Only trust ranges that really sit in front of this server: a trusted peer
# can claim any client IP.
set -eu

dir=/etc/nginx/trusted-proxies
mkdir -p "$dir"

# Refresh from https://www.cloudflare.com/ips-v4 and /ips-v6.
cloudflare="
173.245.48.0/20 103.21.244.0/22 103.22.200.0/22 103.31.4.0/22
141.101.64.0/18 108.162.192.0/18 190.93.240.0/20 188.114.96.0/20
197.234.240.0/22 198.41.128.0/17 162.158.0.0/15 104.16.0.0/13
104.24.0.0/14 172.64.0.0/13 131.0.72.0/22
2400:cb00::/32 2606:4700::/32 2803:f800::/32 2405:b500::/32
2405:8100::/32 2a06:98c0::/29 2c0f:f248::/32
"

cidrs="10.0.0.0/8 172.16.0.0/12 192.168.0.0/16 ${TRUSTED_PROXY_CIDRS:-}"
case "${TRUST_CLOUDFLARE:-false}" in
    true | 1 | yes) cidrs="$cidrs $cloudflare" ;;
esac

real_ip="$dir/real-ip.conf"
geo="$dir/geo.conf"
: > "$real_ip"
: > "$geo"

for cidr in $(printf '%s' "$cidrs" | tr ',' ' '); do
    case "$cidr" in
        *[!0-9a-fA-F:./]*)
            echo "trusted-proxies: invalid CIDR '$cidr' in TRUSTED_PROXY_CIDRS" >&2
            exit 1
            ;;
    esac
    printf 'set_real_ip_from %s;\n' "$cidr" >> "$real_ip"
    printf '%s 1;\n' "$cidr" >> "$geo"
done

echo "trusted-proxies: $(wc -l < "$real_ip" | tr -d ' ') trusted ranges written to $dir"
