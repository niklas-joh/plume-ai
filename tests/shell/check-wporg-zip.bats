#!/usr/bin/env bats
# Tests for bin/check-wporg-zip.sh
#
# Run with: bats tests/shell/check-wporg-zip.bats

SCRIPT="$(cd "$(dirname "$BATS_TEST_FILENAME")/../.." && pwd)/bin/check-wporg-zip.sh"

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

@test "passes a main file that only holds fs_dynamic_init" {
  printf '<?php\n$fs = fs_dynamic_init( array() );\n' > "$WORK/plume/plume.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 0 ]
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
    if [ "$status" -ne 1 ] || [[ "$output" != *"sk_"* ]] || [[ "$output" != *"$target"* ]]; then
      echo "not caught: $target"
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

@test "fails when plume.php still has the premium flavoured Freemius settings" {
  add_sdk
  for line in "'wp_org_gatekeeper' => 'x'," "'is_premium' => true," "'is_premium_only'     => true," "plume_fs()->set_basename( true, __FILE__ );"; do
    rm -f "$WORK/plume.zip"
    add_sdk
    printf '<?php\n%s\n' "$line" >> "$WORK/plume/plume.php"
    make_zip
    run "$SCRIPT" "$WORK/plume.zip"
    if [ "$status" -ne 1 ] || [[ "$output" != *"plume.php"* ]]; then
      echo "not caught: $line"
      return 1
    fi
  done
}

@test "fails with a usage error when the zip is missing" {
  run "$SCRIPT" "$WORK/missing.zip"
  [ "$status" -eq 2 ]
}
