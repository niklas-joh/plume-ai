#!/usr/bin/env bats
# Tests for bin/check-wporg-zip.sh
#
# Run with: bats tests/shell/check-wporg-zip.bats

ROOT="$(cd "$(dirname "$BATS_TEST_FILENAME")/../.." && pwd)"
SCRIPT="$ROOT/bin/check-wporg-zip.sh"

setup() {
  WORK="$(mktemp -d /tmp/check-wporg-zip-XXXXXX)"
  mkdir -p "$WORK/plume/includes/Proxy"
  printf '<?php\nnamespace Plume\\Proxy;\nclass SiteRegistration {}\n' > "$WORK/plume/includes/Proxy/SiteRegistration.php"
  printf '=== Plume ===\nBuy Plume Pro through Freemius at https://checkout.freemius.com/\n' > "$WORK/plume/readme.txt"
  printf '* feat(pro): add plume_pro_ options and Plume\\Pro classes\n' > "$WORK/plume/CHANGELOG.md"
}

teardown() {
  rm -rf "$WORK"
}

make_zip() {
  (cd "$WORK" && zip -qr plume.zip plume)
}

# A key-shaped value built at runtime, so no key-like literal sits in the repo.
fake_key() {
  printf 'sk_%s' "$(printf 'a%.0s' {1..24})"
}

# The free build as it ships: the Freemius snippet in plume.php and the SDK in vendor/freemius.
add_sdk() {
  mkdir -p "$WORK/plume/vendor/freemius/includes"
  printf '<?php\nclass Freemius {}\n' > "$WORK/plume/vendor/freemius/start.php"
  printf '<?php\n$api = "https://api.freemius.com";\n$wp = "https://wp.freemius.com";\nfunction fs_dynamic_init() {}\n' > "$WORK/plume/vendor/freemius/includes/api.php"
  printf '<?php\nrequire_once dirname( __FILE__ ) . "/vendor/freemius/start.php";\n$fs = fs_dynamic_init( array( "is_premium" => false, "is_premium_only" => false ) );\nplume_fs()->set_basename( false, __FILE__ );\n' > "$WORK/plume/plume.php"
}

@test "passes a clean zip (Plume\\Proxy, Freemius in prose and the changelog are allowed)" {
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 0 ]
  [[ "$output" == *"OK"* ]]
}

@test "fails when the zip contains a plume-pro folder" {
  mkdir -p "$WORK/plume/plume-pro"
  printf 'x' > "$WORK/plume/plume-pro/readme.txt"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
}

@test "fails when the SDK sits in a wordpress-sdk subfolder" {
  mkdir -p "$WORK/plume/vendor/freemius/wordpress-sdk"
  printf 'x' > "$WORK/plume/vendor/freemius/wordpress-sdk/start.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
}

@test "fails when the zip contains an includes/Pro folder" {
  mkdir -p "$WORK/plume/includes/Pro"
  printf '<?php\n' > "$WORK/plume/includes/Pro/Thing.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
}

@test "fails on each Freemius or Pro signature in code" {
  for signature in "fs_dynamic_init( \$c );" "class Freemius {}" "freemius/wordpress-sdk" "https://api.freemius.com" "wp.freemius.com" "use Plume\\Pro\\Core;" "'Plume\\\\Pro\\\\X'" "get_option( 'plume_pro_x' );" "'/plume-pro/v1'" "__( 'x', 'plume-pro' );"; do
    rm -f "$WORK/plume.zip"
    printf '<?php\n%s\n' "$signature" > "$WORK/plume/includes/leak.php"
    make_zip
    run "$SCRIPT" "$WORK/plume.zip"
    if [ "$status" -ne 1 ]; then
      echo "not caught: $signature"
      return 1
    fi
  done
}

@test "passes the SDK under vendor/freemius with the snippet in plume.php" {
  add_sdk
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 0 ]
  [[ "$output" == *"OK"* ]]
}

@test "fails closed when plume.php starts the SDK without setting the free flags" {
  printf '<?php\n$fs = fs_dynamic_init( array() );\n' > "$WORK/plume/plume.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"premium flag 'is_premium' is not set to false in plume.php"* ]]
  [[ "$output" == *"premium flag 'is_premium_only' is not set to false in plume.php"* ]]
  [[ "$output" == *"plume.php does not call set_basename with false"* ]]
}

@test "passes the Freemius domains named in readme.txt" {
  printf 'Sends data to https://api.freemius.com and https://wp.freemius.com after opt in.\n' >> "$WORK/plume/readme.txt"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 0 ]
}

@test "fails when class Freemius or fs_dynamic_init is outside the allowed paths" {
  add_sdk
  for signature in "class Freemius {}" "fs_dynamic_init( \$c );"; do
    rm -f "$WORK/plume.zip"
    printf '<?php\n%s\n' "$signature" > "$WORK/plume/includes/leak.php"
    make_zip
    run "$SCRIPT" "$WORK/plume.zip"
    if [ "$status" -ne 1 ] || [[ "$output" != *"includes/leak.php"* ]]; then
      echo "not caught: $signature"
      return 1
    fi
  done
}

@test "fails when a freemius folder sits under includes" {
  add_sdk
  mkdir -p "$WORK/plume/includes/freemius"
  printf 'x' > "$WORK/plume/includes/freemius/readme.txt"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"freemius folder outside"* ]]
}

@test "fails when a freemius folder sits at the plugin root" {
  add_sdk
  mkdir -p "$WORK/plume/freemius"
  printf 'x' > "$WORK/plume/freemius/readme.txt"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"freemius folder outside"* ]]
}

@test "fails on a Plume Pro signature inside vendor/freemius" {
  add_sdk
  printf '<?php\nget_option( "plume_pro_x" );\n' > "$WORK/plume/vendor/freemius/includes/pro.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"vendor/freemius/includes/pro.php"* ]]
}

@test "fails when plume.php requires the SDK but start.php is missing" {
  add_sdk
  rm "$WORK/plume/vendor/freemius/start.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"does not contain it"* ]]
}

@test "fails on a Freemius secret key in plume.php, vendor/freemius and includes" {
  add_sdk
  for target in "plume.php" "vendor/freemius/includes/key.php" "includes/key.php"; do
    rm -f "$WORK/plume.zip"
    printf '<?php\n$k = "%s";\n' "$(fake_key)" >> "$WORK/plume/$target"
    make_zip
    run "$SCRIPT" "$WORK/plume.zip"
    # The line after the sk_ pattern's "found in:" header is the first file it matched.
    first_hit="$(printf '%s\n' "$output" | grep -A1 -F 'sk_[^' | tail -1)"
    if [ "$status" -ne 1 ] || [ "$first_hit" != "plume/$target" ]; then
      echo "not caught: $target (first hit: $first_hit)"
      return 1
    fi
    rm -f "$WORK/plume/includes/key.php" "$WORK/plume/vendor/freemius/includes/key.php"
    add_sdk
  done
}

@test "fails on a literal secret_key setting" {
  add_sdk
  printf "<?php\n\$c = array( 'secret_key' => 'xyz' );\n" > "$WORK/plume/includes/conf.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"secret_key"* ]]
}

# Appends a line to the free plume.php fixture and expects the guard to fail with the given text.
assert_premium_fixture() {
  local content="$1" expected="$2"
  rm -f "$WORK/plume.zip"
  add_sdk
  printf '%b\n' "$content" >> "$WORK/plume/plume.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  if [ "$status" -ne 1 ] || [[ "$output" != *"$expected"* ]]; then
    echo "not caught: $content (expected: $expected)"
    echo "$output"
    return 1
  fi
}

@test "fails when plume.php still has the premium flavoured Freemius settings" {
  assert_premium_fixture "// 'wp_org_gatekeeper' => 'x'," "signature 'wp_org_gatekeeper' found in"
  assert_premium_fixture "\$a = array( 'is_premium' => true );" "premium flag 'is_premium' is true in plume.php"
  assert_premium_fixture "\$a = array( 'is_premium_only'     => true );" "premium flag 'is_premium_only' is true in plume.php"
  assert_premium_fixture "plume_fs()->set_basename( true, __FILE__ );" "plume.php still calls set_basename with true"
}

@test "fails on double quoted premium flags" {
  assert_premium_fixture "\$a = array( \"is_premium\" => TRUE );" "premium flag 'is_premium' is true in plume.php"
  assert_premium_fixture "\$a = array( \"is_premium_only\" => true );" "premium flag 'is_premium_only' is true in plume.php"
}

@test "fails on a premium flag whose key and value sit on separate lines" {
  assert_premium_fixture "\$a = array( 'is_premium'\n    =>\n    true );" "premium flag 'is_premium' is true in plume.php"
  assert_premium_fixture "\$a = array( 'is_premium_only'\n    => true );" "premium flag 'is_premium_only' is true in plume.php"
  assert_premium_fixture "plume_fs()->set_basename(\n    true, __FILE__ );" "plume.php still calls set_basename with true"
}

# The build rewrite, run in a temp copy with a stub autoloader so it needs no composer or npm.
build_tree() {
  command -v rsync > /dev/null || skip "rsync is not installed"
  BUILD="$WORK/build"
  mkdir -p "$BUILD/bin" "$BUILD/includes" "$BUILD/vendor/freemius" "$BUILD/assets"
  cp "$ROOT/bin/build-wporg.sh" "$ROOT/bin/apply-free-freemius-flavour.sh" "$BUILD/bin/"
  cp "$ROOT/plume.php" "$BUILD/plume.php"
  printf '<?php\n' > "$BUILD/vendor/autoload.php"
  printf '<?php\n' > "$BUILD/vendor/freemius/start.php"
  printf '<?php\n' > "$BUILD/includes/a.php"
  printf '=== Plume ===\n' > "$BUILD/readme.txt"
  printf 'x' > "$BUILD/assets/a.js"
}

@test "build-wporg rewrites only the shipped plume.php to the free settings" {
  build_tree
  run bash "$BUILD/bin/build-wporg.sh" --skip-build
  [ "$status" -eq 0 ]
  cmp "$BUILD/plume.php" "$ROOT/plume.php"
  run grep -c "wp_org_gatekeeper" "$BUILD/dist/plume/plume.php"
  [ "$output" = "0" ]
  grep -qE "'is_premium'[[:space:]]+=> false" "$BUILD/dist/plume/plume.php"
  grep -qE "'is_premium_only'[[:space:]]+=> false" "$BUILD/dist/plume/plume.php"
  grep -q "set_basename( false" "$BUILD/dist/plume/plume.php"
  run "$SCRIPT" "$BUILD"/dist/plume-*.zip
  [ "$status" -eq 0 ]
}

@test "build-wporg rewrites double quoted premium flags" {
  build_tree
  sed -i "s/'is_premium'/\"is_premium\"/; s/'is_premium_only'/\"is_premium_only\"/" "$BUILD/plume.php"
  run bash "$BUILD/bin/build-wporg.sh" --skip-build
  [ "$status" -eq 0 ]
  grep -qE '"is_premium_only"[[:space:]]+=> false' "$BUILD/dist/plume/plume.php"
}

@test "build-wporg fails when a premium flag is split across lines" {
  build_tree
  perl -0pi -e "s/'is_premium_only'\s*=>\s*true/'is_premium_only'\n=>\ntrue/" "$BUILD/plume.php"
  run bash "$BUILD/bin/build-wporg.sh" --skip-build
  [ "$status" -eq 1 ]
  [[ "$output" == *"does not have the free Freemius settings"* ]]
}

@test "build-wporg fails when the lines above the gatekeeper are not comments" {
  build_tree
  sed -i '/Automatically removed in the free/d; /auto-generated free version/d' "$BUILD/plume.php"
  run bash "$BUILD/bin/build-wporg.sh" --skip-build
  [ "$status" -eq 1 ]
  [[ "$output" == *"changed shape"* ]]
}

# bin/apply-free-freemius-flavour.sh on its own: it edits the given plume.php in place.
APPLY="$ROOT/bin/apply-free-freemius-flavour.sh"

@test "apply-free-freemius-flavour turns the repo plume.php into the free flavour, twice over" {
  cp "$ROOT/plume.php" "$WORK/plume.php"
  run "$APPLY" "$WORK/plume.php"
  [ "$status" -eq 0 ]
  run grep -c "wp_org_gatekeeper" "$WORK/plume.php"
  [ "$output" = "0" ]
  grep -qE "'is_premium'[[:space:]]+=> false" "$WORK/plume.php"
  grep -qE "'is_premium_only'[[:space:]]+=> false" "$WORK/plume.php"
  grep -q "set_basename( false" "$WORK/plume.php"
  [ ! -e "$WORK/plume.php.bak" ]
  cp "$WORK/plume.php" "$WORK/plume.once.php"
  run "$APPLY" "$WORK/plume.php"
  [ "$status" -eq 0 ]
  cmp "$WORK/plume.php" "$WORK/plume.once.php"
}

@test "apply-free-freemius-flavour leaves the rest of plume.php alone" {
  cp "$ROOT/plume.php" "$WORK/plume.php"
  run "$APPLY" "$WORK/plume.php"
  [ "$status" -eq 0 ]
  # Only the three flag lines, the three gatekeeper lines and the set_basename call may differ.
  run bash -c "diff '$ROOT/plume.php' '$WORK/plume.php' | grep -c '^[<>]'"
  [ "$output" = "9" ]
}

@test "apply-free-freemius-flavour accepts double quoted flags" {
  cp "$ROOT/plume.php" "$WORK/plume.php"
  sed -i "s/'is_premium'/\"is_premium\"/; s/'is_premium_only'/\"is_premium_only\"/" "$WORK/plume.php"
  run "$APPLY" "$WORK/plume.php"
  [ "$status" -eq 0 ]
  grep -qE '"is_premium"[[:space:]]+=> false' "$WORK/plume.php"
  grep -qE '"is_premium_only"[[:space:]]+=> false' "$WORK/plume.php"
}

@test "apply-free-freemius-flavour fails closed on a split flag, a double quoted gatekeeper and a missing snippet" {
  cp "$ROOT/plume.php" "$WORK/split.php"
  perl -0pi -e "s/'is_premium'\s*=>\s*true/'is_premium'\n=>\ntrue/" "$WORK/split.php"
  run "$APPLY" "$WORK/split.php"
  [ "$status" -eq 1 ]
  [[ "$output" == *"does not have the free Freemius settings"* ]]

  cp "$ROOT/plume.php" "$WORK/quoted.php"
  sed -i "s/'wp_org_gatekeeper'/\"wp_org_gatekeeper\"/" "$WORK/quoted.php"
  run "$APPLY" "$WORK/quoted.php"
  [ "$status" -eq 1 ]

  printf '<?php\n// No Freemius snippet here.\n' > "$WORK/none.php"
  run "$APPLY" "$WORK/none.php"
  [ "$status" -eq 1 ]
}

@test "apply-free-freemius-flavour fails when the lines above the gatekeeper are not comments" {
  cp "$ROOT/plume.php" "$WORK/plume.php"
  sed -i '/Automatically removed in the free/d; /auto-generated free version/d' "$WORK/plume.php"
  run "$APPLY" "$WORK/plume.php"
  [ "$status" -eq 1 ]
  [[ "$output" == *"changed shape"* ]]
}

@test "apply-free-freemius-flavour fails with a usage error when the file is missing" {
  run "$APPLY" "$WORK/missing.php"
  [ "$status" -eq 2 ]
}

@test "fails with a usage error when the zip is missing" {
  run "$SCRIPT" "$WORK/missing.zip"
  [ "$status" -eq 2 ]
}
