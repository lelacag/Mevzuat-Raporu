# Türkçe NLP Demo

`mevzuatraporu.com` altında çalışan Zemberek tabanlı yazım / biçim önerisi demosu.

## Bileşenler

- `index.php` — form UI (Orijinal / Önerilen; sarı highlight yalnızca öneride)
- `grammar_helper.php` — UTF-8 ile `ZemberekSuggest` Java sürecini çalıştırır
- `ZemberekSuggest.java` — düzeltme boru hattı
- `TurkishRuleLayer.java` — dört hata sınıfı için kural katmanı: son işlem motoru (A), eğitim verisi hizalayıcı (B), değerlendirme kapısı (C)
- `TurkishRuleLayerIntegrationTest.java` — tokenizasyon öncesi hazırlama ve decode sonrası doğrulama sözleşmelerinin çalıştırılabilir testleri
- `rule_layer_eval.tsv`, `rule_layer_align.tsv` — kural katmanı test verileri
- `zemberek-full.jar` — Zemberek
- `zemberek-data/` — isteğe bağlı sentence normalizer + LM (bkz. alt README)

## Beş Harf test oyunu

`WordGameLookup.java`, test oyununun yerel kelime listesinde bulunmayan beş harfli sözcükleri Zemberek biçimbilimiyle denetler. Çekimli biçimler kabul edilir; yalnızca özel ad veya kısaltma olarak çözümlenen biçimler reddedilir. Bu, bütün geçerli Türkçe sözcüklerin tanınacağı anlamına gelmez.

PHP, Java 17 kaynak dosyası modunu ve mevcut `zemberek-full.jar` dosyasını kullanır; ayrıca derlenmiş sınıf gerekmez. Her liste dışı kontrol yeni bir JVM başlatır ve 25 saniyede zaman aşımına uğrar. Motor çalışmazsa oyun puan vermez ve hata gösterir. Oyun testleri: `php tools/test_word_game.php` ve `php tools/test_word_game.php --mysql`.

## Java güvenliği

`grammar_helper.php` ve `run_zemberek.sh`, CVE-2026-114938 için geçici olarak
`-XX:-UseBASE64Intrinsics` kullanır. Java'yı doğrudan çalıştırırken de bu
seçeneği ekleyin; PHP yardımcısı kendi süreç ortamını oluşturduğundan yalnızca
kabuğa `JAVA_TOOL_OPTIONS` eklemek web yolunu korumaz. JVM'yi dağıtıcının bu
CVE'yi düzelttiğini doğruladığı bir sürüme güncelleyin ve çalışan JVM
süreçlerini yeniden başlatın. Düzeltme doğrulandıktan sonra geçici seçenek
kaldırılabilir.

## Düzeltme boru hattı

1. Token düzeltme (leet decode, apostrof gürültüsü, deasciify, çoklu clitic peel, ek fazlalığı / tekrarlı harf adayları, proper, spell); adayları biçimbilimi ve bağlamla sıralama
2. İsteğe bağlı `TurkishSentenceNormalizer` (veri varsa)
3. Kalıntı peel + soru eki ünlü uyumu (`günde musunuz` → `günde misiniz`)
4. Cümle cilası (bağlama göre `de` ayrımı, noktalama ve büyük/küçük harf)
5. `TurkishRuleLayer` son işlemi: belgisiz özne–yüklem uyumu, bağlaç `da/de` ayrımı, özne/bağlaç sonrası noktalama, nokta sonrası büyük harf

Leet örnek: `3vl3r3 ş3nl1k b1r Gun'du musunuz?` → `Evlere şenlik bir günde misiniz?`

## Bağlama dayalı ek düzeltmesi

Bu adım tek bir kelimeye özel değildir ve üretken yapay zeka kullanmaz. Farklı köklerdeki `Gördükleriminizi` / `Söyledikleriminizi` gibi ek yığılmalarında adaylar üretilip Zemberek ile doğrulanır. Yazımı zaten doğru olan iyelik biçimleri bağlam nedeniyle değiştirilmez.

Birinci / ikinci çoğul kişi adayları için güçlüden zayıfa doğru:

- Aynı cümledeki `bizim/sizin` gibi ilgi hâlindeki zamirler iyelik ipucudur.
- `kendi` ve çekimli fiilin kişisi veya yalın `biz/siz` zamirleri yerel ipucu sağlar. `Sizleri`, `bizleri`, `size` gibi diğer hâllerdeki zamirler iyelik ya da özne olarak sayılmaz.
- Hemen önceki cümlenin son çekimli fiili ile mevcut cümlenin öznesi aynı kişiyse özne sürekliliği tercih edilir. Sıfat-fiildeki iyelik eki veya zarf-fiil özne sayılmaz. Araya başka özneye sahip bir cümle girdiğinde eski ipucu taşınmaz; durum yalnızca o istek ve düzeltme geçişi içinde tutulur.
- Daha güçlü ipucu yoksa birinci çoğul kişiyle kurulan sorularda ikinci çoğul iyelik zayıf varsayılandır.

Örnek:

```text
Sizleri gördükçe dünyayı daha iyi anlıyoruz. Yaapabildikleriminizi anladıkmı?
→ Sizleri gördükçe dünyayı daha iyi anlıyoruz. Yapabildiklerimizi anladık mı?
```

Burada `sizleri` nesnedir; `anlıyoruz` ve `anladık` birinci çoğul kişi özne sürekliliğini destekler. Ancak bu bir anlam garantisi değil, aday sıralama tercihidir: iki iyelik biçimi de dilbilgisel olabilir. Sınırlı ek fazlalığı / tekrarlı harf araması, yerel ipuçları ve hemen önceki cümle kullanılır; genel anlam çözümlemesi veya tüm dilbilgisi hatalarının düzeltilmesi vaat edilmez.

## Yazım, özne–yüklem uyumu ve cümle noktalaması

- `iyiki → iyi ki`, `halbuki → hâlbuki` yüksek güvenli yazım düzeltmeleridir. Sözlükteki kanonik biçimler yeniden parçalanmaz; `hâlbuki → hâlbu ki` gibi bozulmalar engellenir.
- `kalıcaktı → kalacaktı`, `gelicekti → gelecekti` gibi gelecek zaman daralmaları, karakter silen genel aday aramasından önce ele alınır. Değişen ünlünün gerçekten `Fut/FutPart` ekine ait olduğu Zemberek ile doğrulanır; `kalıcıydı` gibi başka yapılar korunur.
- `bende/sende/bizde/sizde`, hemen ardından aynı kişide çekimli bir yüklem gelirse `ben de/sen de/biz de/siz de` olarak ayrılır. `Bende vardım → Ben de vardım`; buna karşılık `Kitap bende kaldı`, `Sende kalem var mı?` korunur. Bu sınırlı bir bağlam kuralıdır, bütün `de/da` belirsizliklerini çözmez.
- Yalın `herkes/kimse/hiçbiri/herbiri/biri` veya `birçok/birkaç/hiçbir/her` ile kurulan tekil isim öbeği özne olduğunda üçüncü çoğul yüklem tekile çevrilir (`TurkishRuleLayer`, aşağıya bakın). Hâl ekli nesne/tamlayan (`herkesi`, `birçok arkadaşımı`, `birçok arkadaşımın`) özne sayılmaz. Başka bir özne, yüklem, cümle sınırı veya koordinasyon geldiğinde kapsam sıfırlanır; `Her gün geldiler` gibi zaman öbekleri özne sayılmaz.
- Yüklemin kökü, olumsuzluğu ve zamanı Zemberek'in biçim üreticisiyle korunur: `aramadılar → aramadı`, `aramıyorlardı → aramıyordu`. Açık çoğul öznelere ait `Arkadaşlarım aramadılar` değiştirilmez.
- `Maalesef` sonrasına otomatik virgül eklenmez; kullanıcının yazdığı virgül silinmez. İki yanında çekimli yüklem bulunan `, hâlbuki` ve `, iyi ki` geçişlerinde `;` tercih edilir. Bu dar kapsamlı bir noktalama tercihidir; bu bağlaçların her kullanımında noktalı virgül zorunlu olduğu iddia edilmez.

Kurallar örnek paragrafa özgü değildir. Regresyonlar tam paragrafın beklenen çıktısını, düzeltilmiş paragrafın değişmeden kalmasını ve yukarıdaki karşı örnekleri kapsar.

## Doğrudan anlatım ve tırnaklar

Tanınan bir bildirme fiilinden (`dedi`, `diye sordu`, `belirtti` vb.) hemen önce gelen tırnaksız `?`, `!` veya `…`, doğrudan anlatım olarak işaretlenir. Noktalama tırnak içinde kalır: `Böyle olur mu? dedi ve gitti.` → `"Böyle olur mu?" dedi ve gitti.` Önceden tırnaklı alıntılar ve bildirme fiili izlemeyen olağan sorular değiştirilmez. Cümle, kendi bitiş işaretini taşıyan bir alıntıyla bitiyorsa tırnaktan sonra ikinci nokta eklenmez: `Şöyle dedi: "Geliyorum."`.

## Kural katmanı (`TurkishRuleLayer`)

Bu demoda sinir ağı modeli veya ince ayar (fine-tuning) kodu yoktur; düzeltme Zemberek biçimbilimi ve kurallarla yapılır. `TurkishRuleLayer` modelden bağımsızdır: bu boru hattının, ileride eklenecek bir modelin ya da `nlp_suggestion_runs.suggestion_text` gibi kayıtlı çıktıların üzerinde aynı şekilde çalışır. Tüm desenler `static final Pattern` olarak bir kez derlenir; biçimbilim örneği iş parçacıkları arasında paylaşılır.

**Mevcut entegrasyon noktaları (Java 17+):**

| Aşama | Gerçek çağrı yolu / durum |
|---|---|
| Canlı çıkarım | [index.php](index.php) → [grammar_helper.php](grammar_helper.php) → [ZemberekSuggest.correct](ZemberekSuggest.java) → `PostProcessor.apply` |
| İnsan denetimli örnek toplama | [nlp_training_lib.php](nlp_training_lib.php): `nlp_training_capture` → inceleme kuyruğu; `nlp_training_accept` → `nlp_corrections_save` → düzeltme sözlüğü dışa aktarımı |
| Eğitim tokenizasyonu / optimizer | Bu çalışma alanında yok. Yeni `DatasetAligner.prepareTraining` API'si, bütün hizalama kontrolleri bittikten sonra verilen model tokenizasyon fonksiyonunu çağırır. |
| Model doğrulama döngüsü | Bu çalışma alanında yok. Yeni `EvaluationGatekeeper.validateDecoded` API'si decode sonrası kapıdır; `evaluate --postprocess` CLI komutu doğrudan bu API'yi kullanır. |

PHP'deki kelime/diff tokenizasyonu bir model tokenizer'ı değildir. Bu değişiklikler sinir ağı ağırlıklarını eğitmez; gelecekteki eğitim kodu aşağıdaki iki yaşam döngüsü noktasını çağırmalıdır. Yalnızca kullanım izni alınmış ve gözden geçirilmiş veri kullanılmalıdır; öneri günlükleri otomatik olarak altın etiket sayılmaz.

Hedeflenen dört sınıf:

| Sınıf | Örnek | Koruma (değişmez) |
|---|---|---|
| `agreement` — belgisiz özne + çoğul yüklem | `Kimse bilgi vermediler.` → `Kimse bilgi vermedi.`; `Hiçbiri gelmediler.` → `Hiçbiri gelmedi.` | `Herkesi suçluyorlar`, `Herkes ve arkadaşlarım geldiler`, `Her gün geldiler` |
| `clitic` — bitişik yazılmış bağlaç `da/de` | `sonrada` → `sonra da`, `Gerçektende` → `Gerçekten de` | `Yata bindik`, `Kitap bende kaldı`, `kimsede`, `birde` |
| `punctuation` — özne/bağlaç sonrası hatalı `;`/`:` | `Herkes;` → `Herkes,`, `ki: bu` → `ki bu` | `Her şey yolunda; yarın…`, `ki: "Geliyorum."` |
| `capitalization` — nokta sonrası küçük harf | `kalacaktı. şu an` → `kalacaktı. Şu an` | `vb. şeyler`, `14.30`, `1. madde`, `mu? dedi` |

Belgisiz özne listesi `herkes, kimse, hiçbiri, herbiri, biri, birisi`; nicelik sözcükleri `her, birçok, birkaç, hiçbir`. Yüklem Zemberek'in biçim üreticisiyle tekile çevrilir; üretilen biçim tek değilse dokunulmaz. `da/de` ayrımı yalnızca bilinen bağlaç/zarf köklerinde ya da kelimenin kendisi tanınmadığı hâlde kök + `-da/-de` çözümlemesi bulunmadığında yapılır. Bağlaç her zaman ünlü uyumuna göre `da/de` yazılır. Bağlantı, e-posta, alan adı ve markdown görselleri maskelenir.

### A. Son işlem motoru

`ZemberekSuggest.correct()` çıktısının son adımıdır. Herhangi bir model çıktısına da uygulanabilir:

```java
TurkishRuleLayer.PostProcessor engine = new TurkishRuleLayer.PostProcessor(TurkishRuleLayer.defaultMorphology());
String fixed = engine.apply(modelOutput);                  // düzeltilmiş metin
TurkishRuleLayer.Result result = engine.process(modelOutput); // metin + kategori bazlı düzenlemeler
List<TurkishRuleLayer.Edit> issues = engine.violations(text);  // yalnızca tespit
```

Sıra: clitic → noktalama → uyum → büyük harf. Çıktı idempotenttir (`apply(apply(x)) == apply(x)`).

### B. Veri hizalama ve ön işleme

TSV (`input`/`target` başlıklı ya da başlıksız) ve JSONL girdiler okunur. `original_text`, `suggestion_text`, `source`, `target` gibi yaygın alan adları tanınır.

- **Girdi:** NFC, satır sonu ve görünmez karakterler (sıfır genişlikli, NBSP) temizlenir. Hatalar **korunur**, çünkü modelin öğreneceği sinyal budur.
- **Hedef:** aynı temizlik yapılır, noktalama boşlukları düzeltilir ve A motoru uygulanır. Böylece dört sınıftaki etiket gürültüsü giderilir.
- **Satırlar:** boş ve yinelenen satırlar atılır. Karakter hata oranı (CER) `--max-pair-cer` eşiğini aşan çiftler hizasız olarak işaretlenir; `--drop-misaligned` verilirse atılır.
- **Rapor:** girdideki sinyaller, altın düzeltme kapsamı ve etiket düzeltmeleri kategori bazında JSON olarak raporlanır.

#### Model tokenizasyonundan önce

`prepareTraining` TSV/JSONL dosyası veya `List<DatasetAligner.Pair>` kabul eder. Dönüş değeri `PreparedTraining<T>` içinde temizlenmiş metin çiftleri, aynı sıradaki tokenizasyon sonuçları ve hizalama raporu bulunur. Önce **bütün split** hizalanır; boş/yinelenen/atılması istenen hizasız kayıtlar hiçbir zaman tokenizer'a ulaşmaz. Kullanılabilir satır kalmazsa, çözülmemiş hizalama bayrakları varsa veya hedefte tespit edilebilir ihlal kalırsa tokenizer çağrılmadan hata verilir. Callback hataları yutulmaz; `null` çıktı kabul edilmez.

Eğitim çerçevesinin dataset yükleyicisinde, token önbelleği ve batch oluşturma adımlarından **önce**:

```java
var morphology = TurkishRuleLayer.defaultMorphology();
var engine = new TurkishRuleLayer.PostProcessor(morphology);
var aligner = new TurkishRuleLayer.DatasetAligner(engine, morphology, 0.6, false, false);
var prepared = aligner.prepareTraining(
        java.nio.file.Path.of("reviewed-train.jsonl"), null, modelTokenizer::encodePair);
// prepared.examples(): çerçevenin input/label tensorlarını birlikte taşıyan örnekleri
// prepared.pairs(): doğrulamada da kullanılabilecek hizalanmış metinler
// prepared.alignment().toJson(): veri hazırlama raporu
```

Buradaki `modelTokenizer::encodePair`, kullanılacak modelin sağlayacağı `(String input, String target) -> T` fonksiyonudur; demoda böyle bir tokenizer yoktur. İki tarafın ayrı ayrı filtrelenmesi veya kaynak hatalarının düzeltilmesi öğrenme sinyalini bozacağından yapılmaz. Örnekte `dropMisaligned=false` inceleme gerektirir; otomatik atma isteniyorsa `true` seçilir. Çevrimdışı `align` komutu ise rapor üretmek için işaretli satırları tutabilir.

### C. Değerlendirme kapısı

Her satır için girdi→hedef ve hedef→tahmin token hizalaması yapılır. Değişen hunk'lar dört sınıfa (çok etiketli) ayrılır. Kategori CER, ilgili hedef token aralıklarının karakter düzenleme mesafesi toplamının bu aralıkların karakter sayısına bölümüdür; örneğin `Sonra da` aralığındaki boşluk da sayılır. Karakter sayımı UTF-16 birimleri değil **Unicode code point** üzerinden yapılır. Kapsamı olmayan kategorinin CER değeri 0'dır; bu, test kapsamı bulunduğu anlamına gelmez (`target_chars` da kontrol edilmelidir).

Kapı şu durumlarda başarısız olur (çıkış kodu 1):
- bir kategorinin CER değeri `--max-category-cer` eşiğini (varsayılan 0) aşarsa,
- tahminde kural ihlali kalırsa (`--allow-violations` verilmedikçe),
- genel CER `--max-overall-cer` eşiğini (CLI varsayılanı 1) aşarsa,
- split boşsa veya herhangi bir satırın girdisi, hedefi ya da tahmini eksik/boşsa,
- altın hedefte tespit edilen kural ihlali varsa (`--allow-violations` bunu geçersiz kılamaz).

Eşikler sonlu ve negatif olmayan sayılar olmalıdır. `NaN`, sonsuzluk ve negatif değerler kullanım hatasıdır. **Doğrulama sırasında hedefler onarılmaz**: önce ayrı veri hazırlama/inceleme aşamasında düzeltilmelidir. Eksik satırlar sessizce atılmaz.

`--flags` her hatayı satır, kategori, hedef ve tahminle TSV olarak yazar.

#### Decode sonrası, checkpoint seçimi öncesi

Her doğrulama batch'i decode edildikten sonra kaynak, gözden geçirilmiş hedef ve **ham** tahmini `EvaluationGatekeeper.Row` olarak toplayın. Bir split/epoch tamamlandığında, metrik kaydı ve checkpoint terfisinden önce:

```java
var gate = new TurkishRuleLayer.EvaluationGatekeeper(engine, morphology, 0, 0, false);
var validation = gate.validateDecoded(rawDecodedRows);
String rawMetrics = validation.raw().toJson();
String correctedMetrics = validation.corrected().toJson();
var deliveredRows = validation.correctedRows();
// Başarılı dönüşten sonra metrikler kaydedilebilir ve checkpoint seçilebilir.
```

`rawDecodedRows` model döngüsünün sağlayacağı `List<EvaluationGatekeeper.Row>` değeridir. Kapı başarısızsa `ValidationFailure` fırlatılır; `failure.result().raw()` ve `.corrected()` reddedilen çıktının iki raporunu da taşır. Çağıran çerçeve bunları kaydetmeli ve başarısız checkpoint'i terfi ettirmemelidir. Kural düzeltmesinin ham modelin hatalarını gizlememesi için **iki rapor da** izlenmelidir. Corpus CER için batch oranlarının ortalaması alınmaz; split'in satırları birlikte değerlendirilir. Bellek kullanımı split büyüklüğüyle artar; bu API bir streaming trainer değildir.

### CLI

```bash
J="java -XX:-UseBASE64Intrinsics -Dfile.encoding=UTF-8 -Xmx512m -cp zemberek-full.jar:. TurkishRuleLayer"
printf '%s' 'Kimse bilgi vermediler. sonrada gideriz.' | $J postprocess   # → Kimse bilgi vermedi. Sonra da gideriz.
$J check --in metin.txt                                                  # ihlal varsa çıkış 1
$J align --in egitim.tsv --out egitim.clean.tsv --report align.json [--drop-misaligned]
$J evaluate --in dogrulama.tsv --model column --report eval.json --flags flags.tsv    # prediction sütunu
$J evaluate --in rule_layer_eval.tsv --model pipeline --max-overall-cer 0             # ZemberekSuggest
$J evaluate --in dogrulama.tsv --model column --postprocess \
  --max-overall-cer 0 --report corrected.json --raw-report raw.json                  # decode sonrası kapı
```

`--postprocess` ile `--report` ve `--flags` düzeltilmiş çıktı değerlendirmesidir; isteğe bağlı `--raw-report` ham skorları ayrıca yazar ve `--postprocess` gerektirir. Kapı başarısız olsa da raporlar yazılır. `--model pipeline` zaten A'dan geçmiş Zemberek çıktısını ölçer; gerçek ham model ölçümü için `--model column` ve modelin decode ettiği tahminler kullanılmalıdır.

Çıkış kodları: `0` başarılı, `1` ihlal/kapı başarısız, `2` kullanım hatası.

**Sınırlar:** Kurallar yalnızca yukarıdaki korumalar içinde deterministiktir; “her durumda %100 doğruluk” garanti edilmez. Biçimbilim belirsizliğinde (örneğin `bende` ↔ `ben de`, tekil iyelikli özne ile nesne ayrımı) değişiklik yapılmaz. Düzeltme yapmamak, yanlış düzeltme yapmaktan önce gelir. Yeni hata kalıpları önce `rule_layer_eval.tsv` dosyasına satır olarak eklenmelidir.

## Düzeltme sözlüğü (admin)

Kaynak `nlp_corrections` tablosudur. Admin kayıt sonrası `grammar-corrections.txt` ve `grammar-corrections-multi.txt` (ve `zemberek-data/` kopyaları) yazılır; Java bir sonraki süreçte dosyaları okur.

- UI: `/turkce-nlp-demo/corrections-admin.php` (`is_admin` veya `manage_nlp_corrections`)
- İlk yükleme / CLI: `php nlp_corrections_seed.php`

## Test ve canlıya derleme

Komutları bu dosyanın bulunduğu dizinde çalıştırın:

```bash
JAVA_TOOL_OPTIONS=-XX:-UseBASE64Intrinsics bash test_morphology_corrections.sh --source
javac -encoding UTF-8 -cp zemberek-full.jar ZemberekSuggest.java TurkishRuleLayer.java
chmod 644 ./*.class
JAVA_TOOL_OPTIONS=-XX:-UseBASE64Intrinsics bash test_morphology_corrections.sh --deployed
```

`--source` (varsayılan) geçici dizine derleyerek test eder; **canlı sınıfları güncellemez**. PHP, `ZemberekSuggest.class`, `TurkishRuleLayer.class` ve iç sınıfları doğrudan çalıştırır; kaynak değişikliğinden sonra yukarıdaki `javac` adımı zorunludur. `--deployed` canlı sınıfları test eder ve herhangi bir ana sınıf kaynağından eskiyse hata verir.

Test betiği önce [TurkishRuleLayerIntegrationTest.java](TurkishRuleLayerIntegrationTest.java) sözleşme testlerini geçici sınıflarla çalıştırır: tokenizer casusu, TSV/JSONL hazırlama, hata yayılımı, ham/düzeltilmiş metrikler, geçersiz altın etiketler, boş veriler, eşik kontrolleri ve dört kategori için tam CER pay/payda doğrulanır. Ardından eski boru hattı regresyonları, kural katmanının CLI çıktıları/çıkış kodları, `rule_layer_eval.tsv` üzerinde birebir eşleşme ve `rule_layer_align.tsv` hizalama raporu doğrulanır. Dağıtım sonrası demo formundan da kontrol edin.

CLI deneme:

```bash
printf '%s' "3vl3r3 ş3nl1k b1r Gun'du musunuz?" | java -XX:-UseBASE64Intrinsics -Dfile.encoding=UTF-8 -cp "zemberek-full.jar:." ZemberekSuggest
```
