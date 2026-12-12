#!/usr/bin/env bash
#
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at https://mozilla.org/MPL/2.0/.

set -uo pipefail

usage() {
  printf '%s\n' 'Usage: post-activation-smoke.sh [--validate-origin] https://site.example.test' >&2
  exit 2
}

valid_ipv6() {
  local address=$1 tail octet explicit
  local -a octets
  local group='[0-9A-Fa-f]{1,4}'
  local ipv4_octet='(0|[1-9][0-9]{0,2})'
  local ipv4="^$ipv4_octet(\.$ipv4_octet){3}$"
  local full="^$group(:$group){7}$"
  local compressed="^($group(:$group)*)?::($group(:$group)*)?$"
  local shortened="^($group(:$group){0,6})?$"

  if [[ $address == *.* ]]; then
    tail=${address##*:}
    [[ $tail =~ $ipv4 ]] || return 1
    IFS=. read -r -a octets <<< "$tail"
    for octet in "${octets[@]}"; do
      (( octet <= 255 )) || return 1
    done
    # A dotted tail occupies two hextets.
    address="${address%:*}:0:0"
  fi

  [[ $address =~ $full ]] && return 0
  [[ $address =~ $compressed ]] || return 1
  # Compression must stand for at least one hextet.
  explicit=${address/::/:}
  explicit=${explicit#:}
  explicit=${explicit%:}
  [[ $explicit =~ $shortened ]]
}

validate_only=0
if [[ "${1:-}" == --validate-origin ]]; then
  validate_only=1
  shift
fi

label='[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?'
hostname="$label(\.$label)*\.?"
ipv6='\[[[:xdigit:].:]*:[[:xdigit:].:]*\]'
origin_pattern="^https://($hostname|$ipv6)(:[0-9]{1,5})?/?$"

[[ $# == 1 && ${1:-} =~ $origin_pattern ]] || usage
origin=${1%/}

if [[ $origin == 'https://['* ]]; then
  address=${origin#https://\[}
  valid_ipv6 "${address%%\]*}" || usage
fi

if [[ $origin =~ :([0-9]+)$ ]]; then
  port=${BASH_REMATCH[1]}
  (( 10#$port >= 1 && 10#$port <= 65535 )) || usage
fi

if (( validate_only )); then
  exit 0
fi

indeterminate=0
for route in /up /admin/login; do
  if status=$(curl --disable --silent --request GET --proto '=https' \
    --max-redirs 0 --connect-timeout 5 --max-time 10 \
    --output /dev/null --write-out '%{http_code}' --url "$origin$route" 2>/dev/null); then
    if [[ $status =~ ^[1-5][0-9]{2}$ ]]; then
      printf '%s HTTP %s\n' "$route" "$status"
      [[ $status == 200 ]] || indeterminate=1
    else
      printf '%s returned no valid HTTP status.\n' "$route" >&2
      indeterminate=1
    fi
  else
    printf '%s did not complete an HTTPS request (curl exit %d).\n' "$route" "$?" >&2
    indeterminate=1
  fi
done

if (( indeterminate )); then
  printf '%s\n' 'Post-activation smoke: product readiness is indeterminate.' >&2
  exit 1
fi

printf '%s\n' 'Post-activation smoke passed.'
