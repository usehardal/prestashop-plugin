#!/usr/bin/env bash
# Build dist/hardalanalytics.zip for PrestaShop Module Manager → Upload a module.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$ROOT/dist"
STAGE="$(mktemp -d)"

cleanup() {
  rm -rf "$STAGE"
}
trap cleanup EXIT

if [[ ! -f "$ROOT/LICENSE" ]]; then
  echo "LICENSE is missing at the repository root." >&2
  exit 1
fi

mkdir -p "$DIST"
rm -f "$DIST/hardalanalytics.zip"

cp -a "$ROOT/hardalanalytics" "$STAGE/hardalanalytics"
cp "$ROOT/LICENSE" "$STAGE/hardalanalytics/LICENSE"

find "$STAGE" -name '.DS_Store' -delete

while IFS= read -r dir; do
  if [[ ! -f "$dir/index.php" ]]; then
    echo "Missing index.php security guard in ${dir#"$STAGE"/}" >&2
    exit 1
  fi
done < <(find "$STAGE/hardalanalytics" -type d)

if [[ ! -f "$STAGE/hardalanalytics/hardalanalytics.php" ]]; then
  echo "Missing hardalanalytics/hardalanalytics.php" >&2
  exit 1
fi

(
  cd "$STAGE"
  zip -qr "$DIST/hardalanalytics.zip" hardalanalytics -x '*.DS_Store'
)

python3 - "$DIST/hardalanalytics.zip" << 'PY'
import sys
import zipfile

path = sys.argv[1]
with zipfile.ZipFile(path) as archive:
    names = archive.namelist()

errors = []
if not any(name == "hardalanalytics/hardalanalytics.php" for name in names):
    errors.append("zip is missing hardalanalytics/hardalanalytics.php")
if not any(name == "hardalanalytics/LICENSE" for name in names):
    errors.append("zip is missing hardalanalytics/LICENSE")
if not any(name == "hardalanalytics/index.php" for name in names):
    errors.append("zip is missing hardalanalytics/index.php")

for name in names:
    if name.startswith("__MACOSX/") or name.endswith(".DS_Store"):
        errors.append("unexpected archive junk: " + name)
        continue
    if not (name == "hardalanalytics" or name.startswith("hardalanalytics/")):
        errors.append("entry is outside the hardalanalytics/ folder: " + name)

dirs = set()
for name in names:
    if not name.startswith("hardalanalytics/"):
        continue
    parts = name.split("/")
    for i in range(1, len(parts)):
        dirs.add("/".join(parts[:i]))

for directory in sorted(dirs):
    guard = directory + "/index.php"
    if guard not in names:
        errors.append("missing index.php in " + directory)

if errors:
    print("\n".join(errors), file=sys.stderr)
    sys.exit(1)

print("Zip layout OK (" + str(len(names)) + " entries)")
PY

echo "Built $DIST/hardalanalytics.zip"
