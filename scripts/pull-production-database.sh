#!/usr/bin/env bash
# Pull a full copy of the production PostgreSQL database onto this PC.
#
# Railway cannot open a connection to this computer, so it cannot place the
# file here. Run this script on the PC. It opens a short private tunnel, runs
# pg_dump, and closes the tunnel. Every table is copied as stored. Patient,
# clinical entry, attachment, and vault columns stay ciphertext. The recovery
# code is not read and the vault is not changed.
#
# The dump file lands in:
#   ~/PractisBase/database-backups/practisbase-full-YYYY-MM-DD-HHMMSS.dump
# On Windows that folder is C:\Users\<you>\PractisBase\database-backups\
#
# One-time, in this same terminal, after the Railway CLI is installed:
#   cd "$HOME/PractisBase"
#   railway login
#   railway link
# Choose the production environment and the Postgres service.
# Do not write the database URL or password into a file.
#
# Daily, run this script with no arguments. Schedule that command.
# Windows Task Scheduler should run scripts/pull-production-database.ps1
# as your own user. A public database address is not required.
#
# Journal file bytes live in private object storage and are not inside the
# dump. Their database rows are included and stay ciphertext.

set -euo pipefail
umask 077

case "$-" in
  *x*)
    echo "Refusing to run under shell tracing. That would print the database password." >&2
    exit 1
    ;;
esac

unset DATABASE_URL DATABASE_PUBLIC_URL PGPASSWORD PGHOST PGPORT PGUSER PGDATABASE || true

die() {
  echo "$1" >&2
  exit 1
}

shred_file() {
  [ -n "${1:-}" ] && [ -f "$1" ] || return 0
  if command -v shred >/dev/null 2>&1; then
    shred -u "$1" 2>/dev/null || rm -f "$1"
  else
    dd if=/dev/zero of="$1" bs=1024 count=8 >/dev/null 2>&1 || true
    rm -f "$1"
  fi
}

redact_stream() {
  sed -E \
    -e 's#(postgres(ql)?://)[^[:space:]]+#\1[redacted]#g' \
    -e 's#(PGPASSWORD=)[^[:space:]]+#\1[redacted]#g' \
    -e 's#(DATABASE_URL=)[^[:space:]]+#\1[redacted]#g' \
    -e 's#(DATABASE_PUBLIC_URL=)[^[:space:]]+#\1[redacted]#g'
}

show_redacted() {
  [ -f "${1:-}" ] || return 0
  redact_stream <"$1" >&2 || true
}

urldecode() {
  local data="$1" out="" hex c
  while [ -n "$data" ]; do
    case "$data" in
      %??*)
        hex=${data:1:2}
        if printf '%s' "$hex" | grep -E -q '^[0-9A-Fa-f][0-9A-Fa-f]$'; then
          c=$(printf '%b' "\\x${hex}")
          out="${out}${c}"
          data=${data:3}
        else
          out="${out}%"
          data=${data:1}
        fi
        ;;
      *)
        out="${out}${data:0:1}"
        data=${data:1}
        ;;
    esac
  done
  printf '%s' "$out"
}

parse_database_url() {
  local url="$1" rest userinfo hostpart long short
  long=$(printf '%s' 'postgres' 'ql')
  short=$(printf '%s' 'postgres')
  case "$url" in
    "$long"://*) rest="${url#"$long"://}" ;;
    "$short"://*) rest="${url#"$short"://}" ;;
    *) return 1 ;;
  esac
  rest="${rest%%\?*}"
  userinfo="${rest%@*}"
  hostpart="${rest##*@}"
  [ "$userinfo" != "$rest" ] || return 1
  case "$userinfo" in
    *:*) ;;
    *) return 1 ;;
  esac
  case "$hostpart" in
    */*) ;;
    *) return 1 ;;
  esac
  PB_USER=$(urldecode "${userinfo%%:*}")
  PB_PASSWORD=$(urldecode "${userinfo#*:}")
  PB_DATABASE=$(urldecode "${hostpart#*/}")
  PB_DATABASE="${PB_DATABASE%%/*}"
  [ -n "$PB_USER" ] && [ -n "$PB_PASSWORD" ] && [ -n "$PB_DATABASE" ]
}

settings_file_is_unsafe() {
  local file="$1"
  [ -f "$file" ] || return 1
  grep -E -q -i '://|DATABASE_URL|DATABASE_PUBLIC_URL|PGPASSWORD|PASSWORD=|SECRET|recovery_code|PRIVATE KEY' "$file"
}

toc_has_table() {
  local toc="$1" table="$2"
  printf '%s\n' "$toc" | grep -E -q "TABLE DATA [^ ]+ ${table}([[:space:]]|$)"
}

load_setting() {
  local key="$1" default="$2" file="$3" value=""
  eval "value=\${$key-}"
  if [ -n "$value" ]; then
    printf '%s' "$value"
    return 0
  fi
  if [ -f "$file" ]; then
    value=$(grep -E "^${key}=" "$file" | tail -n 1 | cut -d= -f2- | tr -d '\r' || true)
    if [ -n "$value" ]; then
      printf '%s' "$value"
      return 0
    fi
  fi
  printf '%s' "$default"
}

safe_label() {
  case "$1" in
    ''|-*|*$'\n'*|*$'\r'*|*[\;\&\|\$\`\<\>\\]*) return 1 ;;
  esac
  return 0
}

display_path() {
  case "$(uname -s)" in
    MINGW*|MSYS*|CYGWIN*)
      if command -v cygpath >/dev/null 2>&1; then
        cygpath -w "$1"
        return 0
      fi
      ;;
  esac
  printf '%s\n' "$1"
}

extend_path() {
  local dir
  [ -d "$HOME/.railway/bin" ] && PATH="$HOME/.railway/bin:$PATH"
  [ -d /opt/homebrew/opt/libpq/bin ] && PATH="/opt/homebrew/opt/libpq/bin:$PATH"
  [ -d /usr/local/opt/libpq/bin ] && PATH="/usr/local/opt/libpq/bin:$PATH"
  if [ -d "/c/Program Files/PostgreSQL" ]; then
    dir=$(find "/c/Program Files/PostgreSQL" -mindepth 2 -maxdepth 2 -type d -name bin 2>/dev/null | sort | tail -n 1 || true)
    [ -n "$dir" ] && PATH="$dir:$PATH"
  fi
  export PATH
}

usage() {
  cat <<EOF
Pull the whole production database onto this PC.

The file lands in:
  $(display_path "${PRACTISBASE_BACKUP_DIR:-$HOME/PractisBase/database-backups}")

Railway cannot copy the file onto this PC. Run this script here.
Clinical rows stay ciphertext. The recovery code is not used.

One-time:
  cd "\$HOME/PractisBase"
  railway login
  railway link

Daily, run this script with no arguments.
EOF
}

self_test() {
  local url toc clean tmp scheme
  scheme="$(printf '%s' 'postgres' 'ql')"
  url="${scheme}$(printf '%s' '://' 'postgres:' 'fixture%2Dpassword' '@db.internal:5432/' 'railway')"
  parse_database_url "$url" || die "self-test: could not parse fixture"
  [ "$PB_USER" = "postgres" ] || die "self-test: user mismatch"
  [ "$PB_PASSWORD" = "fixture-password" ] || die "self-test: password decode mismatch"
  [ "$PB_DATABASE" = "railway" ] || die "self-test: database mismatch"

  url="${scheme}$(printf '%s' '://' 'app:' 'p%40ss%3Aword' '@db.internal:5432/' 'practis')"
  parse_database_url "$url" || die "self-test: could not parse second fixture"
  [ "$PB_USER" = "app" ] || die "self-test: second user mismatch"
  [ "$PB_PASSWORD" = "p@ss:word" ] || die "self-test: special password decode mismatch"
  [ "$PB_DATABASE" = "practis" ] || die "self-test: second database mismatch"

  clean=$(printf '%s\n' "failed $(printf '%s' "$scheme" '://' 'app:' 'p%40ss%3Aword' '@host/practis') PGPASSWORD=fixture-password" | redact_stream)
  case "$clean" in
    *fixture-password*|*p@ss*|*p%40ss*) die "self-test: redaction failed" ;;
  esac
  if printf '%s' "$clean" | grep -F -q -- "$(printf '%s' "$scheme" '://app')"; then
    die "self-test: redaction failed"
  fi
  case "$clean" in
    *'[redacted]'*) ;;
    *) die "self-test: redaction marker missing" ;;
  esac

  toc='2784; 1259 12345 TABLE DATA public patients postgres
2785; 1259 12346 TABLE DATA public clinical_entries postgres
2786; 1259 12347 TABLE DATA medical medical_vaults postgres
2787; 1259 12348 TABLE DATA public clinical_attachments postgres
2788; 1259 12349 TABLE DATA public medical_vault_devices postgres
100; 1259 1 TABLE DATA public users postgres'
  toc_has_table "$toc" patients || die "self-test: patients missing"
  toc_has_table "$toc" clinical_entries || die "self-test: clinical_entries missing"
  toc_has_table "$toc" medical_vaults || die "self-test: medical_vaults missing"
  toc_has_table "$toc" clinical_attachments || die "self-test: clinical_attachments missing"
  toc_has_table "$toc" medical_vault_devices || die "self-test: medical_vault_devices missing"
  if toc_has_table "$toc" not_a_table; then
    die "self-test: false table hit"
  fi

  tmp=$(mktemp "${TMPDIR:-/tmp}/pb-self-test.XXXXXX")
  printf '%s\n' 'PRACTISBASE_RAILWAY_SERVICE=Postgres' >"$tmp"
  if settings_file_is_unsafe "$tmp"; then
    shred_file "$tmp"
    die "self-test: safe settings were rejected"
  fi
  printf '%s\n' "NOTE=$(printf '%s' "$scheme" '://' 'user:secret@host/db')" >"$tmp"
  if ! settings_file_is_unsafe "$tmp"; then
    shred_file "$tmp"
    die "self-test: unsafe settings were accepted"
  fi
  shred_file "$tmp"
  unset PB_USER PB_PASSWORD PB_DATABASE
  echo "self-test ok"
}

tunnel_pid=
tunnel_out=
run_err=
dump_err=
toc_file=
partial=
port=

stop_tunnel() {
  if [ -n "${tunnel_pid:-}" ] && kill -0 "$tunnel_pid" 2>/dev/null; then
    kill -INT "$tunnel_pid" 2>/dev/null || true
    local i
    for i in 1 2 3 4 5 6 7 8 9 10; do
      kill -0 "$tunnel_pid" 2>/dev/null || break
      sleep 0.2
    done
  fi
  tunnel_pid=
}

cleanup() {
  local status=$?
  set +e
  stop_tunnel
  if [ -n "${port:-}" ]; then
    if pg_isready -h 127.0.0.1 -p "$port" >/dev/null 2>&1; then
      echo "The local tunnel on port ${port} may still be open. Close any leftover railway process before the next pull." >&2
    fi
  fi
  shred_file "${tunnel_out:-}"
  shred_file "${run_err:-}"
  shred_file "${dump_err:-}"
  shred_file "${toc_file:-}"
  shred_file "${partial:-}"
  unset PB_USER PB_PASSWORD PB_DATABASE PGPASSWORD PGUSER PGHOST PGPORT PGDATABASE DATABASE_URL DATABASE_PUBLIC_URL raw_url db_url || true
  exit "$status"
}

case "${1:-}" in
  "") ;;
  --self-test)
    self_test
    exit 0
    ;;
  -h|--help)
    usage
    exit 0
    ;;
  *)
    die "This script takes no arguments. Run it with no arguments to pull the database."
    ;;
esac

trap cleanup EXIT

extend_path

home_dir="${PRACTISBASE_BACKUP_HOME:-$HOME/PractisBase}"
dest_dir="${PRACTISBASE_BACKUP_DIR:-$home_dir/database-backups}"
settings_file="$home_dir/backup.env"
mkdir -p "$home_dir" "$dest_dir"

script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
repo_root=$(git -C "$script_dir" rev-parse --show-toplevel 2>/dev/null || true)
if [ -n "$repo_root" ]; then
  case "$dest_dir" in
    "$repo_root"|"$repo_root"/*)
      die "Refusing to write the dump inside the git repository."
      ;;
  esac
fi

if [ ! -f "$settings_file" ]; then
  cat >"$settings_file" <<'EOF'
PRACTISBASE_RAILWAY_SERVICE=Postgres
PRACTISBASE_RAILWAY_ENVIRONMENT=production
PRACTISBASE_BACKUP_KEEP_DAYS=30
EOF
  chmod 600 "$settings_file"
fi

if settings_file_is_unsafe "$settings_file"; then
  die "Remove the database URL and any password from ${settings_file}. This script reads the location from Railway when it runs and must not store it."
fi

service=$(load_setting PRACTISBASE_RAILWAY_SERVICE Postgres "$settings_file")
environment=$(load_setting PRACTISBASE_RAILWAY_ENVIRONMENT production "$settings_file")
keep_days=$(load_setting PRACTISBASE_BACKUP_KEEP_DAYS 30 "$settings_file")

safe_label "$service" || die "The Railway service name cannot be used. Set PRACTISBASE_RAILWAY_SERVICE to the Postgres service name only."
safe_label "$environment" || die "The Railway environment name cannot be used. Set PRACTISBASE_RAILWAY_ENVIRONMENT to the production environment name only."

case "$keep_days" in
  ''|*[!0-9]*) die "PRACTISBASE_BACKUP_KEEP_DAYS must be a number of days, or 0 to keep every file." ;;
esac

env_lc=$(printf '%s' "$environment" | tr '[:upper:]' '[:lower:]')
case "$env_lc" in
  *staging*)
    if [ "${PRACTISBASE_ALLOW_STAGING:-}" != "1" ]; then
      die "This pull is for the production database. Set PRACTISBASE_RAILWAY_ENVIRONMENT to the production environment name."
    fi
    ;;
esac

command -v railway >/dev/null 2>&1 || die "Install the Railway CLI on this PC, then run: railway login"
command -v pg_dump >/dev/null 2>&1 || die "Install the PostgreSQL client tools so pg_dump is on PATH."
command -v pg_restore >/dev/null 2>&1 || die "Install the PostgreSQL client tools so pg_restore is on PATH."
command -v pg_isready >/dev/null 2>&1 || die "Install the PostgreSQL client tools so pg_isready is on PATH."

if ! railway connect --help 2>&1 | grep -q -- '--tunnel-only'; then
  die "Update the Railway CLI. This pull needs railway connect --tunnel-only."
fi

cd "$home_dir"

run_err=$(mktemp "${TMPDIR:-/tmp}/pb-railway.XXXXXX")
chmod 600 "$run_err"
if ! railway status --json >/dev/null 2>"$run_err"; then
  echo "This PC is not linked to the Railway project yet, or the login has expired." >&2
  echo "Railway cannot place the dump on this PC. In this folder, once:" >&2
  echo "  cd \"$home_dir\"" >&2
  echo "  railway login" >&2
  echo "  railway link" >&2
  echo "Choose the production environment and the Postgres service." >&2
  show_redacted "$run_err"
  exit 1
fi
shred_file "$run_err"
run_err=

port=
candidate=
code=0
for candidate in 54732 54733 54734 54735 54736; do
  code=0
  pg_isready -h 127.0.0.1 -p "$candidate" >/dev/null 2>&1 || code=$?
  if [ "$code" -eq 2 ]; then
    port=$candidate
    break
  fi
done
[ -n "$port" ] || die "No free local port for the database tunnel. Close an old pull and try again."

tunnel_out=$(mktemp "${TMPDIR:-/tmp}/pb-tunnel.XXXXXX")
chmod 600 "$tunnel_out"
railway connect "$service" --environment "$environment" --tunnel-only --port "$port" >"$tunnel_out" 2>&1 &
tunnel_pid=$!

ready=0
for _ in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20 21 22 23 24 25 26 27 28 29 30 31 32 33 34 35 36 37 38 39 40 41 42 43 44 45 46 47 48 49 50 51 52 53 54 55 56 57 58 59 60; do
  if pg_isready -h 127.0.0.1 -p "$port" >/dev/null 2>&1; then
    ready=1
    break
  fi
  if ! kill -0 "$tunnel_pid" 2>/dev/null; then
    break
  fi
  sleep 0.5
done

if [ "$ready" -ne 1 ]; then
  echo "The tunnel did not reach Postgres. Link the production project, and set PRACTISBASE_RAILWAY_SERVICE if the database service is not named ${service}." >&2
  show_redacted "$tunnel_out"
  exit 1
fi

run_err=$(mktemp "${TMPDIR:-/tmp}/pb-railway.XXXXXX")
chmod 600 "$run_err"
run_args=(--service "$service" --environment "$environment")
if railway run --help 2>&1 | grep -q -- '--no-local'; then
  run_args+=(--no-local)
fi
raw_url=$(railway run "${run_args[@]}" -- bash -c 'printf %s "$DATABASE_URL"' 2>"$run_err") || {
  echo "Could not read the database location from Railway." >&2
  show_redacted "$run_err"
  exit 1
}
db_url=$(printf '%s\n' "$raw_url" | tr -d '\r' | grep -E -o 'postgres(ql)?://[^[:space:]]+' | head -n 1 || true)
raw_url=
if ! parse_database_url "$db_url"; then
  db_url=
  echo "Railway did not provide a usable database location for the ${service} service." >&2
  show_redacted "$run_err"
  exit 1
fi
db_url=
shred_file "$run_err"
run_err=

stamp=$(date +%Y-%m-%d-%H%M%S)
partial="${dest_dir}/.${stamp}.dump.partial"
final="${dest_dir}/practisbase-full-${stamp}.dump"
dump_err=$(mktemp "${TMPDIR:-/tmp}/pb-dump.XXXXXX")
chmod 600 "$dump_err"

run_pg_dump() {
  PGHOST=127.0.0.1 \
    PGPORT="$port" \
    PGUSER="$PB_USER" \
    PGPASSWORD="$PB_PASSWORD" \
    PGDATABASE="$PB_DATABASE" \
    PGSSLMODE="$1" \
    PGCONNECT_TIMEOUT=20 \
    pg_dump --format=custom --no-owner --no-acl --file="$partial"
}

set +e
run_pg_dump disable 2>"$dump_err"
dump_code=$?
if [ "$dump_code" -ne 0 ] && grep -E -q -i 'ssl|certificate' "$dump_err"; then
  : >"$dump_err"
  rm -f "$partial"
  run_pg_dump require 2>"$dump_err"
  dump_code=$?
fi
set -e
unset PB_PASSWORD PGPASSWORD PB_USER PB_DATABASE

if [ "$dump_code" -ne 0 ]; then
  echo "The database pull failed. No dump was kept." >&2
  show_redacted "$dump_err"
  exit 1
fi
shred_file "$dump_err"
dump_err=

stop_tunnel
shred_file "$tunnel_out"
tunnel_out=

toc_file=$(mktemp "${TMPDIR:-/tmp}/pb-toc.XXXXXX")
chmod 600 "$toc_file"
if ! pg_restore --list "$partial" >"$toc_file" 2>"$toc_file.err"; then
  echo "The dump could not be read back. It was not kept." >&2
  show_redacted "$toc_file.err"
  shred_file "$toc_file.err"
  exit 1
fi
shred_file "$toc_file.err"
data_count=$(grep -c 'TABLE DATA' "$toc_file" || true)
if [ "${data_count:-0}" -eq 0 ]; then
  echo "The dump contained no table data. It was not kept." >&2
  exit 1
fi

missing=
for table in patients clinical_entries medical_vaults clinical_attachments medical_vault_devices; do
  if ! grep -E -q "TABLE DATA [^ ]+ ${table}([[:space:]]|$)" "$toc_file"; then
    missing="${missing} ${table}"
  fi
done
shred_file "$toc_file"
toc_file=

chmod 600 "$partial"
while [ -e "$final" ]; do
  final="${dest_dir}/practisbase-full-${stamp}-${RANDOM}.dump"
done
mv "$partial" "$final"
partial=
chmod 600 "$final"

if command -v sha256sum >/dev/null 2>&1; then
  sha256sum "$final" >"${final}.sha256" && chmod 600 "${final}.sha256" || true
elif command -v shasum >/dev/null 2>&1; then
  shasum -a 256 "$final" >"${final}.sha256" && chmod 600 "${final}.sha256" || true
fi

if [ "$keep_days" -gt 0 ]; then
  find "$dest_dir" -maxdepth 1 -type f \( -name 'practisbase-full-*.dump' -o -name 'practisbase-full-*.dump.sha256' \) -mtime +"$keep_days" -delete || true
fi

bytes=$(wc -c <"$final" | tr -d ' ')
printf '%s ok %s %s\n' "$(date +%Y-%m-%dT%H:%M:%S%z)" "$(basename "$final")" "$bytes" >>"${dest_dir}/pull.log" || true
chmod 600 "${dest_dir}/pull.log" || true

if [ ! -f "${dest_dir}/README.txt" ]; then
  cat >"${dest_dir}/README.txt" <<EOF
PractisBase full database copies
================================

These files are complete PostgreSQL dumps of the production database.
Patient, clinical entry, and vault columns are still ciphertext.
This folder does not contain the recovery code.

Railway cannot copy a dump onto this PC. The daily pull writes the file here:
$(display_path "$dest_dir")

Journal file bytes live in private object storage and are not inside these dumps.
The matching database rows are included and stay ciphertext.

Do not email these files or put them in the git repository.
EOF
  chmod 600 "${dest_dir}/README.txt"
fi

shown=$(display_path "$final")
echo "Wrote ${shown}"
echo "Clinical rows in this file are still ciphertext. The recovery code was not used."
if [ -n "$missing" ]; then
  echo "These clinical tables were not in the database:${missing}"
fi
