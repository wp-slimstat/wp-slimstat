#!/usr/bin/env bash
# Sourced by compare-answers.sh; preload only the CLI capture, not Apache/MySQL.
clock_init() {
  CLOCK_ENV=(-e SLIMSTAT_FROZEN_TIME=)
  [ -n "${SLIMSTAT_FROZEN_TIME:-}" ] || return 0
  case "$SLIMSTAT_FROZEN_TIME" in *[!0-9]*) err 'frozen epoch must be numeric'; return 1 ;; esac
  [ "$SLIMSTAT_FROZEN_TIME" -gt 0 ] && [ $((SLIMSTAT_FROZEN_TIME % 60)) -eq 0 ] \
    || { err 'frozen epoch must be a positive UTC minute'; return 1; }
  local library stamp
  library=$(dc exec -T wp sh -c 'dpkg -L libfaketime | sed -n "\|/libfaketime.so.1$|p"') || return 1
  [ -n "$library" ] || { err 'libfaketime is required for a frozen capture'; return 1; }
  stamp=$(python3 - "$SLIMSTAT_FROZEN_TIME" <<'PY'
import datetime, sys
print(datetime.datetime.fromtimestamp(int(sys.argv[1]), datetime.timezone.utc).strftime('%Y-%m-%d %H:%M:%S'))
PY
  ) || return 1
  # Advance microseconds per wall-clock call so native uniqid() cannot spin forever.
  # The PHP guard rejects crossing the pinned second; hrtime() remains real.
  CLOCK_ENV=(-e "LD_PRELOAD=$library" -e "FAKETIME=@$stamp i0.000001" -e TZ=UTC
    -e FAKETIME_DONT_FAKE_MONOTONIC=1 -e NO_FAKE_STAT=1
    -e "SLIMSTAT_FROZEN_TIME=$SLIMSTAT_FROZEN_TIME")
}

clock_wpc() {
  dc exec -T -u www-data "${CLOCK_ENV[@]}" wp wp --path=/var/www/html "$@"
}
