#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")"
if [ "$#" -lt 1 ]; then
  echo "Drag the NDJSON export ZIP into Terminal or enter its full path."
  read -r -p "Export path: " export_path
else
  export_path="$1"
fi
engine="${2:-mariadb}"
case "$engine" in mysql|mariadb) ;; *) echo "Use mysql or mariadb"; exit 2;; esac
output="$PWD/convertico-$engine-$(date +%Y%m%d-%H%M%S).json"
python3 benchmark/tests/performance/private-benchmark.py "$export_path" --engine "$engine" --output "$output"
