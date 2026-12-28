#!/usr/bin/env bats
# Tests for bin/build-pro.sh (the Freemius stamp and the zip checks)
#
# Run with: bats tests/shell/build-pro.bats
#
# The script runs in a temporary copy of the repository with a fake composer, so no
# network is used and the real checkout is never modified.

REPO_ROOT="$(cd "$(dirname "$BATS_TEST_FILENAME")/../.." && pwd)"
CLASS_FILE="includes/Licensing/Freemius.php"

setup() {
  TMP="$(mktemp -d)"
  WORK="$TMP/repo"
  mkdir -p "$WORK/bin" "$WORK/plume-pro/includes/Licensing" "$WORK/plume-pro/vendor/freemius/wordpress-sdk" "$TMP/fakebin"

  cp "$REPO_ROOT/bin/build-pro.sh" "$WORK/bin/build-pro.sh"
  cp "$REPO_ROOT/plume-pro/$CLASS_FILE" "$WORK/plume-pro/$CLASS_FILE"
  printf '<?php\n/**\n * Plugin Name: Plume Pro\n * Version: 9.9.9\n */\n' > "$WORK/plume-pro/plume-pro.php"
  printf '=== Plume Pro ===\n' > "$WORK/plume-pro/readme.txt"
  printf '<?php\n' > "$WORK/plume-pro/vendor/autoload.php"
  printf '<?php\n' > "$WORK/plume-pro/vendor/freemius/wordpress-sdk/start.php"
  for entry in calendar inbox plan-week site-setup site-words site-check; do
    mkdir -p "$WORK/plume-pro/assets/build/$entry"
    printf 'console.log(1);\n' > "$WORK/plume-pro/assets/build/$entry/index.js"
    printf '.a{}\n' > "$WORK/plume-pro/assets/build/$entry/index.css"
    printf '.a{}\n' > "$WORK/plume-pro/assets/build/$entry/index-rtl.css"
    printf '<?php return [];\n' > "$WORK/plume-pro/assets/build/$entry/index.asset.php"
  done

  # A fake composer: the fixture already holds a vendor folder.
  printf '#!/usr/bin/env bash\nexit 0\n' > "$TMP/fakebin/composer"
  chmod +x "$TMP/fakebin/composer"
  PATH="$TMP/fakebin:$PATH"

  # Public values the script stamps, read from the script so the tests never repeat them.
  STAMPED_ID="$(sed -n "s/^FS_PRODUCT_ID='\([^']*\)'.*/\1/p" "$REPO_ROOT/bin/build-pro.sh")"
  STAMPED_KEY="$(sed -n "s/^FS_PUBLIC_KEY='\([^']*\)'.*/\1/p" "$REPO_ROOT/bin/build-pro.sh")"
}

teardown() {
  rm -rf "$TMP"
}

build() {
  run bash "$WORK/bin/build-pro.sh" --version 9.9.9 --skip-build
}

zip_file() {
  echo "$WORK/dist-pro/plume-pro-9.9.9.zip"
}

@test "stamps the product id and public key into the zip and leaves the source alone" {
  build
  [ "$status" -eq 0 ]
  [ -f "$(zip_file)" ]

  stamped="$(unzip -p "$(zip_file)" "plume-pro/$CLASS_FILE")"
  [[ "$stamped" == *"public const PRODUCT_ID = '$STAMPED_ID';"* ]]
  [[ "$stamped" == *"public const PUBLIC_KEY = '$STAMPED_KEY';"* ]]
  [[ "$stamped" != *"public const PRODUCT_ID = '';"* ]]
  # The inline fs_dynamic_init() call in the zip uses stamped values, not method calls.
  [[ "$stamped" == *"'$STAMPED_ID',"* ]]
  [[ "$stamped" == *"'$STAMPED_KEY',"* ]]

  # The copy in the (temporary) working tree is untouched, and so is the real checkout.
  cmp "$WORK/plume-pro/$CLASS_FILE" "$REPO_ROOT/plume-pro/$CLASS_FILE"
  grep -qF "public const PRODUCT_ID = '';" "$REPO_ROOT/plume-pro/$CLASS_FILE"
  [ ! -e "$WORK/plume-pro/$CLASS_FILE.bak" ]
}

@test "ships the Freemius SDK and no secret-shaped text" {
  build
  [ "$status" -eq 0 ]
  unzip -l "$(zip_file)" | grep -qF "plume-pro/vendor/freemius/wordpress-sdk/start.php"

  unpacked="$TMP/unpacked"
  mkdir -p "$unpacked"
  unzip -q "$(zip_file)" -d "$unpacked"
  run grep -rIE "(^|[^A-Za-z0-9_])sk_[^'\"[:space:]]{20,}" "$unpacked"
  [ "$status" -eq 1 ]
}

@test "ships the committed pictures in assets/img" {
  mkdir -p "$WORK/plume-pro/assets/img"
  cp "$REPO_ROOT/plume-pro/assets/img/site-setup-card.webp" "$WORK/plume-pro/assets/img/"
  build
  [ "$status" -eq 0 ]
  unzip -l "$(zip_file)" | grep -qF "plume-pro/assets/img/site-setup-card.webp"
}

@test "the build log prints the product id but not the public key" {
  build
  [ "$status" -eq 0 ]
  [[ "$output" == *"$STAMPED_ID"* ]]
  [[ "$output" != *"$STAMPED_KEY"* ]]
}

@test "fails and leaves no zip when a constant is not empty in the source" {
  sed -i.bak "s/public const PRODUCT_ID = '';/public const PRODUCT_ID = '1';/" "$WORK/plume-pro/$CLASS_FILE"
  rm -f "$WORK/plume-pro/$CLASS_FILE.bak"
  build
  [ "$status" -eq 1 ]
  [[ "$output" == *"stamp points moved"* ]]
  [ -z "$(ls "$WORK"/dist-pro/*.zip 2> /dev/null)" ]
}

@test "fails and leaves no zip when a constant line is missing" {
  grep -v "public const PUBLIC_KEY = '';" "$WORK/plume-pro/$CLASS_FILE" > "$TMP/class.php"
  cp "$TMP/class.php" "$WORK/plume-pro/$CLASS_FILE"
  build
  [ "$status" -eq 1 ]
  [[ "$output" == *"stamp points moved"* ]]
  [ -z "$(ls "$WORK"/dist-pro/*.zip 2> /dev/null)" ]
}

@test "fails when a constant line appears twice" {
  printf "\tpublic const PRODUCT_ID = '';\n" >> "$WORK/plume-pro/$CLASS_FILE"
  build
  [ "$status" -eq 1 ]
  [[ "$output" == *"stamp points moved"* ]]
  [ -z "$(ls "$WORK"/dist-pro/*.zip 2> /dev/null)" ]
}

@test "fails and leaves no zip when a fs_dynamic_init call line is missing" {
  grep -v "=> self::product_id()," "$WORK/plume-pro/$CLASS_FILE" > "$TMP/class.php"
  cp "$TMP/class.php" "$WORK/plume-pro/$CLASS_FILE"
  build
  [ "$status" -eq 1 ]
  [[ "$output" == *"fs_dynamic_init() call moved"* ]]
  [ -z "$(ls "$WORK"/dist-pro/*.zip 2> /dev/null)" ]
}

@test "fails and leaves no zip when a fs_dynamic_init call line is duplicated" {
  printf "\t'id' => self::product_id(),\n" >> "$WORK/plume-pro/$CLASS_FILE"
  build
  [ "$status" -eq 1 ]
  [[ "$output" == *"fs_dynamic_init() call moved"* ]]
  [ -z "$(ls "$WORK"/dist-pro/*.zip 2> /dev/null)" ]
}

@test "fails and leaves no zip when a secret key shaped value is planted" {
  # Built at run time, so no key-shaped literal sits in the repository.
  planted="sk_$(printf 'a%.0s' {1..24})"
  printf "<?php\n\$value = '%s';\n" "$planted" > "$WORK/plume-pro/includes/Planted.php"
  build
  [ "$status" -eq 1 ]
  [[ "$output" == *"secret key"* ]]
  [[ "$output" != *"$planted"* ]]
  [ -z "$(ls "$WORK"/dist-pro/*.zip 2> /dev/null)" ]
}

@test "fails and leaves no zip when the Freemius SDK is missing from the zip" {
  rm -rf "$WORK/plume-pro/vendor/freemius"
  build
  [ "$status" -eq 1 ]
  [[ "$output" == *"SDK"* ]]
  [ -z "$(ls "$WORK"/dist-pro/*.zip 2> /dev/null)" ]
}

@test "fails and leaves no zip when a Pro bundle is missing" {
  for file in calendar/index.js calendar/index.css inbox/index.asset.php inbox/index-rtl.css plan-week/index.css site-setup/index.js site-words/index.js site-check/index.js; do
    mv "$WORK/plume-pro/assets/build/$file" "$TMP/held"
    build
    [ "$status" -eq 1 ]
    [[ "$output" == *"plume-pro/assets/build/$file is missing"* ]]
    [ -z "$(ls "$WORK"/dist-pro/*.zip 2> /dev/null)" ]
    mv "$TMP/held" "$WORK/plume-pro/assets/build/$file"
  done
}
