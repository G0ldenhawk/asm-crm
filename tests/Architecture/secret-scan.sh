#!/usr/bin/env bash
set -euo pipefail

project_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
repository_root=$(cd "${project_root}/../.." && pwd)
scan_paths=(projects/commercial-crm-platform .github/workflows/commercial-crm-foundation.yml)

if git -C "${project_root}" rev-parse --show-toplevel >/dev/null 2>&1 \
    && [[ "$(git -C "${project_root}" rev-parse --show-toplevel)" == "${project_root}" ]]; then
    repository_root="${project_root}"
    scan_paths=(.)
fi
pattern='(-----BEGIN (RSA|EC|OPENSSH|DSA) PRIVATE KEY-----|AKIA[0-9A-Z]{16}|ASIA[0-9A-Z]{16}|gh[pousr]_[A-Za-z0-9]{30,}|xox[baprs]-[A-Za-z0-9-]{20,}|sk-(proj-)?[A-Za-z0-9_-]{32,}|AIza[0-9A-Za-z_-]{35})'
found=0

while IFS= read -r -d '' path; do
    if [[ "${path}" == 'tests/Architecture/secret-scan.sh' \
        || "${path}" == 'projects/commercial-crm-platform/tests/Architecture/secret-scan.sh' ]]; then
        continue
    fi

    if [[ ! -f "${repository_root}/${path}" ]]; then
        continue
    fi

    if grep -IHnE "${pattern}" "${repository_root}/${path}"; then
        found=1
    fi
done < <(
    git -C "${repository_root}" ls-files \
        --cached \
        --others \
        --exclude-standard \
        -z \
        -- \
        "${scan_paths[@]}"
)

if [[ ${found} -ne 0 ]]; then
    echo "High-confidence secret signature found in tracked project files." >&2
    exit 1
fi

echo "secret scan: PASS"
