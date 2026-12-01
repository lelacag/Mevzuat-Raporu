#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT
case "${1:---source}" in
  --source)
    CLASS_DIR="$WORK_DIR/classes"
    mkdir "$CLASS_DIR"
    javac -encoding UTF-8 -cp "$SCRIPT_DIR/zemberek-full.jar" \
      -d "$CLASS_DIR" "$SCRIPT_DIR/ZemberekSuggest.java" "$SCRIPT_DIR/TurkishRuleLayer.java"
    ;;
  --deployed)
    CLASS_DIR="$SCRIPT_DIR"
    for name in ZemberekSuggest TurkishRuleLayer; do
      if [[ ! -f "$name.class" || "$name.java" -nt "$name.class" ]]; then
        printf 'Deployed %s.class is missing or older than the source. Rebuild before testing.\n' "$name" >&2
        exit 1
      fi
    done
    ;;
  *)
    printf 'Usage: %s [--source|--deployed]\n' "$0" >&2
    exit 2
    ;;
esac

TEST_CLASS_DIR="$WORK_DIR/test-classes"
mkdir "$TEST_CLASS_DIR"
javac -encoding UTF-8 -cp "$SCRIPT_DIR/zemberek-full.jar:$CLASS_DIR" \
  -sourcepath "$TEST_CLASS_DIR" -d "$TEST_CLASS_DIR" "$SCRIPT_DIR/TurkishRuleLayerIntegrationTest.java"
java -Dfile.encoding=UTF-8 -Xmx512m \
  -cp "$SCRIPT_DIR/zemberek-full.jar:$CLASS_DIR:$TEST_CLASS_DIR" TurkishRuleLayerIntegrationTest

passed=0

check_case() {
  local input="$1"
  local expected="$2"
  local actual
  actual="$(printf '%s' "$input" | java -Dfile.encoding=UTF-8 \
    -cp "$SCRIPT_DIR/zemberek-full.jar:$CLASS_DIR" ZemberekSuggest)"
  if [[ "$actual" != "$expected" ]]; then
    printf 'FAIL\nInput:    %s\nExpected: %s\nActual:   %s\n' \
      "$input" "$expected" "$actual" >&2
    exit 1
  fi
  passed=$((passed + 1))
}

paragraph='Herkez geçen günkü toplantıda bende vardım sandı, halbuki ben hiç gitmemiştim. Maalesef bir çok arkadaşım, herşeyin yolunda gittiğini düşünerek beni aramadılar bile. Oysaki projeyi birlikte bitirecektik, iyiki kendi başıma hareket etmişim. Şuan anlıyorum ki, bu iş de tıpkı geçen seneki gibi yarım kalıcaktı. Hiç kimse sorumluluk alıp da elini taşın altına koymuyor, sonra da herkes birbirini suçluyorlar.'
corrected_paragraph='Herkes geçen günkü toplantıda ben de vardım sandı; hâlbuki ben hiç gitmemiştim. Maalesef birçok arkadaşım, her şeyin yolunda gittiğini düşünerek beni aramadı bile. Oysaki projeyi birlikte bitirecektik; iyi ki kendi başıma hareket etmişim. Şu an anlıyorum ki, bu iş de tıpkı geçen seneki gibi yarım kalacaktı. Hiç kimse sorumluluk alıp da elini taşın altına koymuyor, sonra da herkes birbirini suçluyor.'
check_case "$paragraph" "$corrected_paragraph"
check_case "$corrected_paragraph" "$corrected_paragraph"
check_case 'Bende vardım.' 'Ben de vardım.'
check_case 'Sende geldin.' 'Sen de geldin.'
check_case 'Bizde geldik.' 'Biz de geldik.'
check_case 'Sizde vardınız.' 'Siz de vardınız.'
check_case 'Kitap bende kaldı.' 'Kitap bende kaldı.'
check_case 'Sende kalem var mı?' 'Sende kalem var mı?'
check_case 'Kitap bizde kaldı.' 'Kitap bizde kaldı.'
check_case 'İyiki geldin.' 'İyi ki geldin.'
check_case 'İyi ki geldin.' 'İyi ki geldin.'
check_case 'Halbuki biliyordum.' 'Hâlbuki biliyordum.'
check_case 'Yarın gelicekti.' 'Yarın gelecekti.'
check_case 'Burada kalıcaktık.' 'Burada kalacaktık.'
check_case 'Bunu yapıcaktım.' 'Bunu yapacaktım.'
check_case 'İz kalıcıydı.' 'İz kalıcıydı.'
check_case 'Herkes birbirini suçluyorlar.' 'Herkes birbirini suçluyor.'
check_case 'Herkesi suçluyorlar.' 'Herkesi suçluyorlar.'
check_case 'Herkese soruyorlar.' 'Herkese soruyorlar.'
check_case 'Birçok arkadaşım beni aramadılar.' 'Birçok arkadaşım beni aramadı.'
check_case 'Birçok arkadaşımı aramadılar.' 'Birçok arkadaşımı aramadılar.'
check_case 'Birçok arkadaşımın evini aradılar.' 'Birçok arkadaşımın evini aradılar.'
check_case 'Arkadaşlarım beni aramadılar.' 'Arkadaşlarım beni aramadılar.'
check_case 'Birçok öğrenci geldiler.' 'Birçok öğrenci geldi.'
check_case 'Birkaç öğrenci gelmişlerdi.' 'Birkaç öğrenci gelmişti.'
check_case 'Herkes aramıyorlardı.' 'Herkes aramıyordu.'
check_case 'Hiç kimse gelmediler.' 'Hiç kimse gelmedi.'
check_case 'Herkes geldi, arkadaşlarım gittiler.' 'Herkes geldi, arkadaşlarım gittiler.'
check_case 'Herkes ve arkadaşlarım geldiler.' 'Herkes ve arkadaşlarım geldiler.'
check_case 'Maalesef birçok arkadaşım gelmedi.' 'Maalesef birçok arkadaşım gelmedi.'
check_case 'Maalesef, bugün gelemedim.' 'Maalesef, bugün gelemedim.'
check_case 'Gelecektik, iyiki geldik.' 'Gelecektik; iyi ki geldik.'
check_case 'Geldi, halbuki yorgundu.' 'Geldi; hâlbuki yorgundu.'
check_case 'Geldi, ama yorgundu.' 'Geldi, ama yorgundu.'
check_case \
  'Böyle olur mu? dedi ve gitti.' \
  '"Böyle olur mu?" dedi ve gitti.'
check_case \
  'Böyle olur mu? Dedi ve gitti.' \
  '"Böyle olur mu?" dedi ve gitti.'
check_case \
  '"Böyle olur mu?" dedi ve gitti.' \
  '"Böyle olur mu?" dedi ve gitti.'
check_case \
  'Böyle olur mu?' \
  'Böyle olur mu?'
check_case \
  'Böyle olur mu? Sonra gitti.' \
  'Böyle olur mu? Sonra gitti.'
check_case \
  'Böyle olur mu? dedi. Sonra gitti.' \
  '"Böyle olur mu?" dedi. Sonra gitti.'
check_case \
  'Unutlacak şeyler var.' \
  'Unutulacak şeyler var.'
check_case \
  'Bize test@example.com adresinden yazın.' \
  'Bize test@example.com adresinden yazın.'
check_case \
  'Saat 14.30 oldu.' \
  'Saat 14.30 oldu.'
check_case \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Yaapabildikleriminizi anladıkmı?' \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Yapabildiklerimizi anladık mı?'
check_case \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Yapabildikleriminizi anladık mı?' \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Yapabildiklerimizi anladık mı?'
check_case \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Söyledikleriminizi anladık mı?' \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Söylediklerimizi anladık mı?'
check_case \
  'Bizleri gördükçe dünyayı daha iyi anlıyorsunuz. Gördükleriminizi anladınız mı?' \
  'Bizleri gördükçe dünyayı daha iyi anlıyorsunuz. Gördüklerinizi anladınız mı?'
check_case \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Sizin yapabildikleriminizi anladıkmı?' \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Sizin yapabildiklerinizi anladık mı?'
check_case \
  'Biz sizin yapabildikleriminizi anladık mı?' \
  'Biz sizin yapabildiklerinizi anladık mı?'
check_case \
  'Bizleri gördükçe yapabildikleriminizi anladık mı?' \
  'Bizleri gördükçe yapabildiklerinizi anladık mı?'
check_case \
  'Yapabildiklerimizi konuşuyorlar. Gördükleriminizi anladık mı?' \
  'Yapabildiklerimizi konuşuyorlar. Gördüklerinizi anladık mı?'
check_case \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Yağmur yağıyor. Gördükleriminizi anladık mı?' \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Yağmur yağıyor. Gördüklerinizi anladık mı?'
check_case \
  'Anlıyoruz. Anlıyoruz. Gördükleriminizi anladık mı?' \
  'Anlıyoruz. Anlıyoruz. Gördüklerimizi anladık mı?'
check_case \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Yapabildiklerinizi anladık mı?' \
  'Sizleri gördükçe dünyayı daha iyi anlıyoruz. Yapabildiklerinizi anladık mı?'
check_case \
  'Kendi gördükleriminizi anladık mı?' \
  'Kendi gördüklerimizi anladık mı?'
check_case \
  'Yaapabildiklerimizi anladık mı?' \
  'Yapabildiklerimizi anladık mı?'
check_case \
  'Yaapabildikleriminizi anladıkmı?' \
  'Yapabildiklerinizi anladık mı?'
check_case \
  'Biz Gördükleriminizi anladık mı?' \
  'Biz Gördüklerimizi anladık mı?'
check_case \
  'Siz Gördükleriminizi anladık mı?' \
  'Siz Gördüklerinizi anladık mı?'
check_case \
  'Söyledikleriminizi anladık mı?' \
  'Söylediklerinizi anladık mı?'
check_case \
  'Yapabildiklerimizi anladık mı?' \
  'Yapabildiklerimizi anladık mı?'
check_case \
  'Öğrencilerimizin başarısını gördük.' \
  'Öğrencilerimizin başarısını gördük.'
check_case \
  '3vl3r3 ş3nl1k b1r Gun'"'"'du musunuz?' \
  'Evlere şenlik bir günde misiniz?'
check_case \
  'Saat kaç oldu?' \
  'Saat kaç oldu?'
check_case \
  'Gerçektende çok güzeldi. sonrada geldiler mi?' \
  'Gerçekten de çok güzeldi. Sonra da geldiler mi?'
check_case \
  'Herkes; toplantıya geldi. Anlıyorum ki: kimse bilgi vermediler.' \
  'Herkes, toplantıya geldi. Anlıyorum ki kimse bilgi vermedi.'

# --- TurkishRuleLayer: post-processor (A), dataset aligner (B), evaluation gatekeeper (C) ---

rule_layer() {
  java -Dfile.encoding=UTF-8 -Xmx512m -cp "$SCRIPT_DIR/zemberek-full.jar:$CLASS_DIR" TurkishRuleLayer "$@"
}

expect_status() {
  local expected="$1"
  local label="$2"
  shift 2
  local status=0
  "$@" >"$WORK_DIR/stdout" 2>"$WORK_DIR/stderr" || status=$?
  if [[ "$status" != "$expected" ]]; then
    printf 'FAIL %s: exit %s, expected %s\n' "$label" "$status" "$expected" >&2
    cat "$WORK_DIR/stdout" "$WORK_DIR/stderr" >&2
    exit 1
  fi
  passed=$((passed + 1))
}

expect_file() {
  local label="$1"
  local expected="$2"
  local file="$3"
  if [[ "$(cat "$file")" != "$expected" ]]; then
    printf 'FAIL %s\nExpected:\n%s\nActual:\n%s\n' "$label" "$expected" "$(cat "$file")" >&2
    exit 1
  fi
  passed=$((passed + 1))
}

expect_contains() {
  local label="$1"
  local needle="$2"
  local file="$3"
  if ! grep -qF -- "$needle" "$file"; then
    printf 'FAIL %s: %s not found in\n%s\n' "$label" "$needle" "$(cat "$file")" >&2
    exit 1
  fi
  passed=$((passed + 1))
}

raw='Kimse bilgi vermediler. sonrada gideriz. Herkes; geldi. Biliyorum ki: geldi.'
clean='Kimse bilgi vermedi. Sonra da gideriz. Herkes, geldi. Biliyorum ki geldi.'
printf '%s' "$raw" >"$WORK_DIR/raw.txt"
printf '%s' "$clean" >"$WORK_DIR/clean.txt"
expect_status 0 'postprocess' rule_layer postprocess --in "$WORK_DIR/raw.txt"
expect_file 'postprocess output' "$clean" "$WORK_DIR/stdout"
expect_status 0 'postprocess idempotent' rule_layer postprocess --in "$WORK_DIR/clean.txt"
expect_file 'postprocess idempotent output' "$clean" "$WORK_DIR/stdout"
expect_status 1 'check flags violations' rule_layer check --in "$WORK_DIR/raw.txt"
expect_status 0 'check accepts clean text' rule_layer check --in "$WORK_DIR/clean.txt"
expect_status 2 'usage error' rule_layer evaluate

# Every fixture row must come out of the full pipeline exactly (overall CER 0).
expect_status 0 'evaluate pipeline gate' rule_layer evaluate --in rule_layer_eval.tsv \
  --model pipeline --max-overall-cer 0 --report "$WORK_DIR/eval.json"
expect_contains 'evaluate report' '"exact_rows": 31' "$WORK_DIR/eval.json"
# Uncorrected input must be rejected by the gate.
expect_status 1 'evaluate input gate' rule_layer evaluate --in rule_layer_eval.tsv --model input

printf 'input\ttarget\tprediction\n%s\t%s\t%s\n' "$raw" "$clean" "$raw" >"$WORK_DIR/decoded.tsv"
expect_status 0 'evaluate decoded lifecycle' rule_layer evaluate --in "$WORK_DIR/decoded.tsv" \
  --postprocess --max-overall-cer 0 --report "$WORK_DIR/corrected.json" --raw-report "$WORK_DIR/raw.json"
expect_contains 'postprocessed gate passes' '"passed": true' "$WORK_DIR/corrected.json"
expect_contains 'postprocessed exact output' '"exact_rows": 1' "$WORK_DIR/corrected.json"
expect_contains 'raw gate failures preserved' '"passed": false' "$WORK_DIR/raw.json"
expect_contains 'raw errors preserved' '"exact_rows": 0' "$WORK_DIR/raw.json"
expect_status 2 'raw report needs postprocessing' rule_layer evaluate --in "$WORK_DIR/decoded.tsv" \
  --raw-report "$WORK_DIR/invalid.json"
expect_status 2 'reject NaN threshold' rule_layer evaluate --in "$WORK_DIR/decoded.tsv" --max-category-cer NaN
expect_status 2 'reject infinite threshold' rule_layer evaluate --in "$WORK_DIR/decoded.tsv" --max-overall-cer Infinity

printf 'input\ttarget\tprediction\nBitti.\tBitti.\tGeldi.\n' >"$WORK_DIR/rejected.tsv"
expect_status 1 'failed lifecycle reports' rule_layer evaluate --in "$WORK_DIR/rejected.tsv" \
  --postprocess --max-overall-cer 0 --report "$WORK_DIR/rejected.json" --raw-report "$WORK_DIR/rejected-raw.json"
expect_contains 'corrected failure report' '"passed": false' "$WORK_DIR/rejected.json"
expect_contains 'raw failure report' '"passed": false' "$WORK_DIR/rejected-raw.json"
printf 'input\ttarget\tprediction\nSonrada geldik.\tSonrada geldik.\tSonrada geldik.\n' >"$WORK_DIR/dirty-gold.tsv"
expect_status 1 'invalid gold is rejected' rule_layer evaluate --in "$WORK_DIR/dirty-gold.tsv" --postprocess
printf 'input\ttarget\tprediction\n' >"$WORK_DIR/empty.tsv"
expect_status 1 'empty evaluation is rejected' rule_layer evaluate --in "$WORK_DIR/empty.tsv" --postprocess
printf '{"input":"Bitti.","target":"Bitti.","prediction":"Bitti."}\n{"input":"Bitti.","prediction":"Bitti."}\n' \
  >"$WORK_DIR/missing-target.jsonl"
expect_status 1 'incomplete rows are not skipped' rule_layer evaluate --in "$WORK_DIR/missing-target.jsonl" \
  --postprocess --report "$WORK_DIR/missing-target.json"
expect_contains 'incomplete row counted' '"rows": 2' "$WORK_DIR/missing-target.json"
printf 'input\ttarget\tprediction\nBitti.\tBitti.\t\n' >"$WORK_DIR/missing-prediction.tsv"
expect_status 1 'missing prediction is rejected' rule_layer evaluate --in "$WORK_DIR/missing-prediction.tsv" --postprocess

expect_status 0 'align' rule_layer align --in rule_layer_align.tsv \
  --out "$WORK_DIR/aligned.tsv" --report "$WORK_DIR/align.json"
expect_file 'align output' "$(printf '%s\n' \
  $'input\ttarget' \
  $'Kimse bilgi vermediler.\tKimse bilgi vermedi.' \
  $'Sonrada gideriz.\tSonra da gideriz.' \
  $'Herkes; toplantıya geldi.\tHerkes, toplantıya geldi.' \
  $'Anlıyorum ki: bu iş bitmeyecek.\tAnlıyorum ki bu iş bitmeyecek.' \
  $'Bu iş kalıcaktı. şuan anlıyorum.\tBu iş kalacaktı. Şu an anlıyorum.' \
  $'Herkes geç kaldılar .\tHerkes geç kaldı.' \
  $'Herkesi suçluyorlar.\tHerkesi suçluyorlar.' \
  $'Yarın sabah erkenden yola çıkacağız.\tToplantı ertelendi.')" "$WORK_DIR/aligned.tsv"
expect_contains 'align duplicates' '"dropped_duplicates": 1' "$WORK_DIR/align.json"
expect_contains 'align empty rows' '"dropped_empty": 1' "$WORK_DIR/align.json"
expect_contains 'align misaligned' '"flagged_misaligned": 1' "$WORK_DIR/align.json"
expect_contains 'align label fixes' \
  '"target_label_fixes": {"agreement": 1, "clitic": 1, "punctuation": 2, "capitalization": 1}' \
  "$WORK_DIR/align.json"
expect_status 0 'align drop misaligned' rule_layer align --in rule_layer_align.tsv \
  --out "$WORK_DIR/aligned-strict.tsv" --report "$WORK_DIR/align-strict.json" --drop-misaligned
expect_contains 'align dropped misaligned' '"dropped_misaligned": 1' "$WORK_DIR/align-strict.json"

printf '%s morphology correction cases passed (%s).\n' "$passed" "${1:---source}"
