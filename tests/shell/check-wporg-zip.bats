#!/usr/bin/env bats
# Tests for bin/check-wporg-zip.sh
#
# Run with: bats tests/shell/check-wporg-zip.bats

SCRIPT="$(cd "$(dirname "$BATS_TEST_FILENAME")/../.." && pwd)/bin/check-wporg-zip.sh"

setup() {
  WORK="$(mktemp -d /tmp/check-wporg-zip-XXXXXX)"
  mkdir -p "$WORK/plume/includes/Proxy"
  for entry in admin settings editor seo images background commands designer; do
    mkdir -p "$WORK/plume/assets/$entry"
    printf 'console.log(1);\n' > "$WORK/plume/assets/$entry/index.js"
    printf '<?php return [];\n' > "$WORK/plume/assets/$entry/index.asset.php"
  done
  for entry in admin settings editor seo images designer; do
    printf '.a{}\n' > "$WORK/plume/assets/$entry/index.css"
    printf '.a{}\n' > "$WORK/plume/assets/$entry/index-rtl.css"
  done
  mkdir -p "$WORK/plume/assets/card"
  printf 'console.log(1);\n' > "$WORK/plume/assets/card/index.js"
  printf '<?php return [];\n' > "$WORK/plume/assets/card/index.asset.php"
  printf '.a{}\n' > "$WORK/plume/assets/card/index.css"
  mkdir -p "$WORK/plume/assets/samples"
  printf 'x' > "$WORK/plume/assets/samples/cafe.webp"
  printf 'x' > "$WORK/plume/assets/samples/site-setup.webp"
  for style in clear magazine mosaic showcase sidebar poster; do
    printf 'x' > "$WORK/plume/assets/samples/design-$style.webp"
  done
  for feel in theme professional stylish playful painted strict solid colourful; do
    printf 'x' > "$WORK/plume/assets/samples/feel-$feel.webp"
  done
  mkdir -p "$WORK/plume/assets/samples/fonts"
  printf 'x' > "$WORK/plume/assets/samples/fonts/OFL.txt"
  for font in public-sans-400 public-sans-700 bodoni-moda-400 jost-400 bagel-fat-one-400 nunito-400 \
    caveat-brush-400 karla-400 archivo-400 archivo-700 dela-gothic-one-400 bricolage-grotesque-400 \
    bricolage-grotesque-700; do
    printf 'x' > "$WORK/plume/assets/samples/fonts/$font.woff2"
  done
  mkdir -p "$WORK/plume/assets/fonts"
  printf 'x' > "$WORK/plume/assets/fonts/fraunces-latin-600.0a1b2c3d.woff2"
  printf 'x' > "$WORK/plume/assets/fonts/OFL.txt"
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

@test "passes a clean zip (Plume\\Proxy, Freemius in prose and the changelog are allowed)" {
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 0 ]
  [[ "$output" == *"OK"* ]]
}

@test "passes a checkout.freemius.com link in code (the Upgrade page may link out)" {
  printf '<?php\n$url = "https://checkout.freemius.com/product/47394/plan/1/?billing_cycle=monthly";\n' > "$WORK/plume/includes/link.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 0 ]
  [[ "$output" == *"OK"* ]]
}

@test "passes the customer portal and licence recovery links in code (the Plan and Usage card may link out)" {
  printf '<?php\n$a = "https://customers.freemius.com/store/23302/";\n$b = "https://dashboard.freemius.com/license-recovery/47394/plume-pro/";\n' > "$WORK/plume/includes/link.php"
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

@test "fails when the sample page's photo is missing" {
  rm "$WORK/plume/assets/samples/cafe.webp"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"assets/samples/cafe.webp is missing"* ]]
}

@test "fails when the Plan and usage card's picture is missing" {
  rm "$WORK/plume/assets/samples/site-setup.webp"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"assets/samples/site-setup.webp is missing"* ]]
}

@test "fails when a look's font is missing" {
  rm "$WORK/plume/assets/samples/fonts/karla-400.woff2"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"assets/samples/fonts/karla-400.woff2 is missing"* ]]
}

@test "fails when the zip contains the Freemius SDK folder" {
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

@test "passes the one expression uninstall.php needs to keep Plume Pro's rows" {
  printf "<?php\n\$wpdb->esc_like( 'plume_pro_' ) . '%%';\n" > "$WORK/plume/uninstall.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 0 ]
}

@test "fails on any other use of the Pro prefix in uninstall.php" {
  printf "<?php\n\$wpdb->esc_like( 'plume_pro_' );\ndelete_option( 'plume_pro_x' );\n" > "$WORK/plume/uninstall.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
}

@test "fails on that expression in any other file" {
  printf "<?php\n\$wpdb->esc_like( 'plume_pro_' );\n" > "$WORK/plume/includes/uninstall.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
}

@test "fails when the compiled admin bundle is missing (npm run build was skipped)" {
  rm "$WORK/plume/assets/admin/index.js"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"assets/admin/index.js is missing"* ]]
}

@test "fails when any other bundle is missing" {
  rm "$WORK/plume/assets/seo/index.js"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"assets/seo/index.js is missing"* ]]
}

@test "fails when the settings bundle is missing" {
  rm "$WORK/plume/assets/settings/index.js"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"assets/settings/index.js is missing"* ]]
}

@test "fails when the card for AI apps is missing" {
  rm "$WORK/plume/assets/card/index.js"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"assets/card/index.js is missing"* ]]
}

@test "does not accept a bundle path nested deeper in the zip" {
  rm -r "$WORK/plume/assets/admin"
  mkdir -p "$WORK/plume/includes/x/assets/admin"
  printf 'x' > "$WORK/plume/includes/x/assets/admin/index.js"
  printf 'x' > "$WORK/plume/includes/x/assets/admin/index.asset.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
}

@test "fails when a screen's right to left stylesheet is missing" {
  rm "$WORK/plume/assets/seo/index-rtl.css"
  make_zip
  run bash "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"assets/seo/index-rtl.css is missing"* ]]
}

@test "fails when the admin bundle's asset file is missing" {
  rm "$WORK/plume/assets/admin/index.asset.php"
  make_zip
  run "$SCRIPT" "$WORK/plume.zip"
  [ "$status" -eq 1 ]
  [[ "$output" == *"index.asset.php is missing"* ]]
}

@test "fails when the display font or its licence is missing" {
  for file in "$WORK"/plume/assets/fonts/fraunces-* "$WORK/plume/assets/fonts/OFL.txt"; do
    mv "$file" "$WORK/held"
    rm -f "$WORK/plume.zip"
    make_zip
    run "$SCRIPT" "$WORK/plume.zip"
    [ "$status" -eq 1 ] || return 1
    mv "$WORK/held" "$file"
  done
}

@test "fails with a usage error when the zip is missing" {
  run "$SCRIPT" "$WORK/missing.zip"
  [ "$status" -eq 2 ]
}
