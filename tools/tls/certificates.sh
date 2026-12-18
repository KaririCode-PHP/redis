#!/usr/bin/env bash
# Writes a throwaway certificate authority and a server certificate it
# signed, for the TLS port of the integration servers (SPEC-001 §16): the
# server certificate names localhost and 127.0.0.1, as the loopback
# certificate of Redis's own utils/gen-test-certs.sh does. Keys are P-256,
# valid for two days; nothing here is ever used outside a test run.
#
# Usage: tools/tls/certificates.sh <directory>
#   then: redis-server --tls-port 6390 --tls-cert-file <directory>/server.crt
#         --tls-key-file <directory>/server.key --tls-ca-cert-file <directory>/ca.crt
#         --tls-auth-clients no
#   and:  REDIS_TLS_ENDPOINT=tcp://127.0.0.1:6390 REDIS_TLS_CA=<directory>/ca.crt
set -euo pipefail

DIR="${1:?usage: tools/tls/certificates.sh <directory>}"
mkdir -p "$DIR"
cd "$DIR"

openssl ecparam -name prime256v1 -genkey -noout -out ca.key
openssl req -x509 -new -key ca.key -sha256 -days 2 -subj '/O=KaririCode Redis tests/CN=Test certificate authority' -out ca.crt

openssl ecparam -name prime256v1 -genkey -noout -out server.key
openssl req -new -key server.key -subj '/O=KaririCode Redis tests/CN=localhost' -out server.csr
cat > server.ext <<'EXT'
basicConstraints = CA:FALSE
keyUsage = digitalSignature, keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = DNS:localhost, IP:127.0.0.1
EXT
openssl x509 -req -in server.csr -CA ca.crt -CAkey ca.key -CAcreateserial -sha256 -days 2 -extfile server.ext -out server.crt
rm -f server.csr server.ext ca.srl
chmod 600 ca.key server.key
echo "certificates written to $DIR: ca.crt, server.crt, server.key"
