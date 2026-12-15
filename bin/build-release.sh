#!/usr/bin/env bash
#
# Build a clean WordPress plugin release zip from the current working tree.
#
# Usage:  bin/build-release.sh
# Output: dist/wb-listora-<version>.zip
#
# Excluded from the zip: dev tooling, source maps, tests, plans, dotfiles,
# vendor dev deps, build configs. What ships: PHP runtime + built JS/CSS +
# templates + languages + readme + license.

set -euo pipefail

SKIP_BROWSER_SMOKE=0
for arg in "$@"; do
  case "$arg" in
    --skip-browser-smoke) SKIP_BROWSER_SMOKE=1 ;;
    *) echo "unknown flag: $arg" >&2; exit 2 ;;
  esac
done

SLUG="wb-listora"
PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST_DIR="${PLUGIN_DIR}/dist"
STAGE_DIR="${DIST_DIR}/${SLUG}"

VERSION="$(grep -m1 "Version:" "${PLUGIN_DIR}/${SLUG}.php" | awk -F': *' '{print $2}' | tr -d ' \r\n')"

if [ -z "${VERSION}" ]; then
  echo "✗ Could not read Version from ${SLUG}.php"
  exit 1
fi

echo "→ Building ${SLUG} v${VERSION}"

cd "${PLUGIN_DIR}"

# 1. Install runtime PHP deps without dev packages
if [ -f composer.json ]; then
  echo "→ composer install --no-dev"
  composer install --no-dev --optimize-autoloader --quiet
fi

# 2. Build JS/CSS assets
if [ -f package.json ]; then
  echo "→ npm install + build"
  if [ ! -d node_modules ]; then
    npm install --silent
  fi
  npm run build --silent
fi

# 2b. Refresh the compiled PHP translation catalogues.
#
# WordPress 6.5+ loads `.l10n.php` in PREFERENCE to `.mo`, so shipping a
# `.l10n.php` older than its `.po` ships the OLD translations no matter how
# correct the .po and .mo are — and every catalogue check still reports 100%.
# The i18n toolchain's compile step does not emit these despite `makePhp: true`
# in .wbcom-i18n.json, so the release regenerates them itself rather than
# trusting that someone remembered. coding-rules Rule 11 fails the build if
# they are stale, but this makes the zip correct by construction.
if [ -d languages ] && command -v wp >/dev/null 2>&1; then
  echo "→ wp i18n make-php languages"
  wp i18n make-php languages --quiet || echo "  (make-php failed — check Rule 11 before shipping)"
fi

# 3. Stage clean copy
rm -rf "${DIST_DIR}"
mkdir -p "${STAGE_DIR}"

rsync -a --delete \
  --exclude='.git' \
  --exclude='/.*' \
  --exclude='/libs/edd-sl-sdk/vendor/' \
  --exclude='.github/' \
  --exclude='.gitignore' \
  --exclude='.gitattributes' \
  --exclude='.gitmodules' \
  --exclude='.gitkeep' \
  --exclude='.bundled-from' \
  --exclude='.editorconfig' \
  --exclude='.distignore' \
  --exclude='.wbcom-i18n.json' \
  --exclude='.wbcom-i18n-glossary.json' \
  --exclude='.DS_Store' \
  --exclude='.phpunit.result.cache' \
  --exclude='.idea/' \
  --exclude='.vscode/' \
  --exclude='/tools/' \
  --exclude='node_modules/' \
  --exclude='/tests/' \
  --exclude='/plan/' \
  --exclude='/plans/' \
  --exclude='/audit/' \
  --exclude='.contract-audit-baseline.json' \
  --exclude='/docs/' \
  --exclude='/dist/' \
  --exclude='/bin/' \
  --exclude='/src/' \
  --exclude='*.map' \
  --exclude='package.json' \
  --exclude='package-lock.json' \
  --exclude='composer.json' \
  --exclude='composer.lock' \
  --exclude='webpack.config.js' \
  --exclude='phpcs.xml' \
  --exclude='phpcs.xml.dist' \
  --exclude='phpstan.neon' \
  --exclude='phpstan-baseline.neon' \
  --exclude='phpstan-bootstrap.php' \
  --exclude='phpstan-stubs/' \
  --exclude='phpunit.xml' \
  --exclude='phpunit.xml.dist' \
  --exclude='wpml-config.xml.bak' \
  --exclude='CLAUDE.md' \
  --exclude='AGENTS.md' \
  --exclude='/.wp-env.json' \
  --exclude='/.wp-env.override.json' \
  --exclude='/*.mjs' \
  --exclude='*.log' \
  --exclude='wp-content/' \
  --exclude='libs/wbcom-credits-sdk/CHANGELOG.md' \
  --exclude='libs/wbcom-credits-sdk/README.md' \
  --exclude='libs/wbcom-credits-sdk/composer.json' \
  --exclude='libs/wbcom-credits-sdk/docs/' \
  --exclude='libs/wbcom-credits-sdk/ROADMAP.md' \
  --exclude='libs/wbcom-credits-sdk/CONSUMERS.md' \
  --exclude='/vendor/wbcom-credits-sdk/' \
  --exclude='/vendor/wbcom-credits-sdk' \
  ./ "${STAGE_DIR}/"

# 3.1. Credits SDK zip-leak guard (1.1.0 regression).
# In 1.1.0 the Wbcom Credits SDK lived as a git submodule at
# vendor/wbcom-credits-sdk and leaked its dev artifacts into the customer
# zip. It has since been re-homed composer-free to libs/wbcom-credits-sdk/.
# The rsync excludes above (a) hard-drop any stray legacy
# vendor/wbcom-credits-sdk path so the leak can never recur, and (b) strip
# the live SDK's dev-only docs (CHANGELOG/README/composer.json) from the
# shipped libs/ copy. Runtime SDK code under libs/wbcom-credits-sdk/src/
# and templates/ still ships — it powers credit features.

# Re-restore composer dev deps after build
if [ -f composer.json ]; then
  composer install --quiet
fi

# 3.4. Translation gate - a release never ships a stale .pot or a locale under 95%.
python3 "${PLUGIN_DIR}/bin/check-i18n-catalogue.py" || { echo "ERROR: translation gate failed (see above)"; exit 1; }

# 3.5. Browser smoke gate — refuses to package unless a fresh green smoke
# report exists. Protects first-hand customer experience: no release ships
# unless a run of docs/qa/AGENT_SMOKE_RUNBOOK.md (dispatched to Sonnet via
# the portfolio /wp-plugin-smoke skill, combo mode) reported
# zero failures and zero debug_log_issues.
SMOKE_REPORT="${PLUGIN_DIR}/docs/qa/.last-smoke-pass.json"
COVERAGE_GATE="${PLUGIN_DIR}/bin/smoke-coverage-gate.py"
echo "→ Smoke gate"
if [ "${SKIP_BROWSER_SMOKE}" -eq 1 ]; then
  echo "  WARN: browser smoke gate skipped (--skip-browser-smoke). Not for customer releases."
elif [ ! -f "${SMOKE_REPORT}" ]; then
  echo "  FAIL: no browser smoke report at ${SMOKE_REPORT}" >&2
  echo "        Run /wp-plugin-smoke combo from this directory first." >&2
  echo "        Emergency only: rerun with --skip-browser-smoke." >&2
  exit 30
else
  REPORT_VERSION="$(grep -oE '"release_version"[[:space:]]*:[[:space:]]*"[^"]+"' "${SMOKE_REPORT}" | head -1 | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' || true)"
  if [ "${REPORT_VERSION}" != "${VERSION}" ]; then
    echo "  FAIL: smoke report version (${REPORT_VERSION}) doesn't match release version (${VERSION})" >&2
    echo "        Rerun /wp-plugin-smoke combo against HEAD before packaging." >&2
    exit 30
  fi
  # Failures are judged by ORIGIN, and smoke-coverage-gate.py owns that call
  # because it can parse JSON: `from` (our bug) blocks, `for` (theme / other
  # plugin / browser limit) is reported but does not hold OUR release hostage
  # to a defect in someone else's product. This grep cannot tell the two apart,
  # so it now runs ONLY as the no-python3 fallback, where blocking on any
  # failure is the safe read.
  if ! command -v python3 >/dev/null 2>&1; then
    # Parse the smoke report as JSON. A grep on one line cannot see a pretty-printed
    # list, so failing reports used to pass this gate. Returns 0 only when every
    # named key is absent or empty; an unreadable report counts as not empty.
    smoke_list_empty() {
        node -e '
            const fs = require("fs");
            let d;
            try { d = JSON.parse(fs.readFileSync(process.argv[1], "utf8")); }
            catch (e) { console.error("  smoke report is not valid JSON: " + e.message); process.exit(1); }
            for (const k of process.argv.slice(2)) {
                const v = d[k];
                const n = v == null ? 0 : Array.isArray(v) ? v.length : typeof v === "object" ? Object.keys(v).length : (v ? 1 : 0);
                if (n) { console.error("  " + k + ": " + n + (n === 1 ? " entry" : " entries")); process.exit(1); }
            }' "$@"
    }
    if ! smoke_list_empty "${SMOKE_REPORT}" failures hard_fails; then
      echo "  FAIL: smoke report has failures and python3 is unavailable to triage them by origin." >&2
      echo "        Install python3, or clear the failures before packaging." >&2
      exit 30
    fi
  fi
  # As with failures, debug.log entries are judged by ORIGIN and the coverage
  # gate owns that call because it can parse JSON. This grep runs only as the
  # no-python3 fallback, where blocking on any entry is the safe read.
  if ! command -v python3 >/dev/null 2>&1; then
    if ! smoke_list_empty "${SMOKE_REPORT}" debug_log_issues; then
      echo "  FAIL: smoke report recorded debug.log entries and python3 is unavailable to triage them by origin." >&2
      exit 30
    fi
  fi

  # Coverage gate (v2) - see bin/smoke-coverage-gate.py for the full rationale.
  #
  # Short version: the gate used to ask only "did the walk find anything?",
  # never "did the walk look?". A 10%-coverage walk with two whole sections
  # unexecuted would have opened it. v1 fixed that with a skipped>executed
  # ratio; v2 replaces the ratio because section D grows on every bug fix
  # forever, so a ratio gets harder to pass each release purely because the
  # suite got better - and that pressures people toward --skip-browser-smoke.
  #
  # v2 checks: no empty section, every [CORE] row ran, every D row added for
  # THIS release ran, plus an absolute floor.
  if command -v python3 >/dev/null 2>&1; then
    if ! COVERAGE_ERR="$( python3 "${COVERAGE_GATE}" "${SMOKE_REPORT}" "${VERSION}" )"; then
      echo "  FAIL: smoke walk did not cover enough to gate a release." >&2
      printf '        %s\n' "${COVERAGE_ERR}" >&2
      echo "        Run the [CORE] rows in docs/qa/AGENT_SMOKE_RUNBOOK.md, then re-walk the rest." >&2
      exit 30
    fi
  else
    echo "  WARN: python3 unavailable - coverage gate skipped, only failures were checked."
  fi

  echo "  smoke report OK"
fi

# 4. Zip
ZIP_PATH="${DIST_DIR}/${SLUG}-${VERSION}.zip"
cd "${DIST_DIR}"
# zip(1) stores tiny files such as the index.php "Silence is golden" stubs
# uncompressed, which leaves plain PHP readable inside the archive and gets the
# upload blocked by the store firewall. Deflate every entry instead.
python3 - "${ZIP_PATH}" "${SLUG}" <<'PY'
import os
import sys
import zipfile

out, root = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as zf:
    for folder, dirs, files in os.walk(root):
        dirs.sort()
        for name in sorted(files):
            path = os.path.join(folder, name)
            zf.write(path, path)
PY
if [ "$(LC_ALL=C grep -a -c '<?php' "${ZIP_PATH}" || true)" != "0" ]; then
  echo "  FAIL: plain-text PHP found inside the zip (an entry was stored uncompressed)." >&2
  rm -f "${ZIP_PATH}"
  exit 33
fi

# 4.1. Zip-content assertion — the 1.1.0 zip-leak guard, verified.
# Excludes can silently rot (a rename, a new submodule path, an rsync flag
# change). This re-reads the finished zip and refuses to ship if the leak
# recurred, or if the live SDK loader the plugin depends on went missing.
echo "→ Zip-content assertion"
ZIP_LIST="$(unzip -Z1 "${ZIP_PATH}")"

# (a) No legacy submodule path may appear anywhere in the zip.
if printf '%s\n' "${ZIP_LIST}" | grep -qE '(^|/)vendor/wbcom-credits-sdk(/|$)'; then
  echo "  FAIL: vendor/wbcom-credits-sdk leaked into the zip (1.1.0 regression)." >&2
  echo "        Remove the stray submodule path; the SDK lives at libs/wbcom-credits-sdk/." >&2
  rm -f "${ZIP_PATH}"
  exit 31
fi

# (b) The live SDK dev artifacts must not ship.
if printf '%s\n' "${ZIP_LIST}" | grep -qE 'libs/wbcom-credits-sdk/(CHANGELOG\.md|README\.md|ROADMAP\.md|CONSUMERS\.md|composer\.json|docs/.*)$'; then
  echo "  FAIL: bundled SDK dev artifacts (CHANGELOG/README/composer.json) leaked into the zip." >&2
  rm -f "${ZIP_PATH}"
  exit 31
fi

# (c) Every bundled library that ships a src/ tree MUST land that src/ in the
# zip. The 1.2.1 regression shipped the SDK loaders but an unanchored .distignore
# `src` glob stripped EVERY libs/**/src — disabling credit AND license/update
# features on every fresh install. The old guard only checked the loader file
# (which the `src` glob never touched), so it sailed straight past the real bug.
# This walks each libs/*/src present in the staged tree and refuses to ship
# unless its PHP source actually made it into the finished zip.
for sdk_src_dir in "${STAGE_DIR}"/libs/*/src; do
  [ -d "${sdk_src_dir}" ] || continue
  lib_name="$(basename "$(dirname "${sdk_src_dir}")")"
  rel="libs/${lib_name}/src/"
  if ! printf '%s\n' "${ZIP_LIST}" | grep -qE "${rel}.+\.php\$"; then
    echo "  FAIL: bundled library source ${rel} is in the staged tree but missing from the zip." >&2
    echo "        A .distignore/exclude glob stripped it — the feature it powers would break (1.2.1 regression)." >&2
    rm -f "${ZIP_PATH}"
    exit 31
  fi
done
echo "  zip contents OK"

# 5. Cleanup stage
rm -rf "${STAGE_DIR}"

SIZE_BYTES="$(stat -f%z "${ZIP_PATH}" 2>/dev/null || stat -c%s "${ZIP_PATH}")"
SIZE_KB="$((SIZE_BYTES / 1024))"

echo ""
echo "✓ ${SLUG}-${VERSION}.zip — ${SIZE_KB} KB"
echo "  ${ZIP_PATH}"
