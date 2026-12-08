<?php

function word_game_test_day(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
}

function word_game_test_normalize(string $word): string {
    if (!mb_check_encoding($word, 'UTF-8')) {
        throw new DomainException('Kelime geçerli Türkçe karakterlerden oluşmalıdır.');
    }
    $word = trim($word);
    if (class_exists('Normalizer')) {
        $word = Normalizer::normalize($word, Normalizer::FORM_C);
    }
    return mb_strtoupper(strtr($word, ['i' => 'İ', 'ı' => 'I']), 'UTF-8');
}

function word_game_test_dictionary(): array {
    // Original, deliberately limited test vocabulary; not a general Turkish dictionary.
    static $words = null;
    if ($words === null) {
        $words = array_fill_keys(preg_split('/\s+/u', trim(
            'KABAK KAPAK KAYAK KAYIK KATIK KATIR SATIR SATIM SATIN SAYIN YAYIN YALIN YALIM SALIM SALIK BALIK BATIK BATIL KATIL KATİL KALIN KALIM KALAN KALAY KOLAY DOLAY DOLAP DOLAK SOLAK SOLUK SALAK SALAM KELAM KALEM KİLER KİLİM KİLİT ÇELİK ÇELİM DELİK DELİL GELİN GELİŞ GELİR SERİN SERİM DERİN DENİZ BENİZ BENEK DENEK DİLEK DİREK KAZIK KAZAK KASIK KASAP KASİS KASIM KASIT YASAK YATAK YATIK YANIK TANIK SANIK SAKİN BASIK BASIN BASIM BASİT BAŞAK BAŞKA TABAK TABAN TABİP TARAK TARAF TARIM TARİH SABAN SABAH SAMAN ZAMAN KARAR ZARAR YARAR KARIN KARIK KARŞI KARMA KARNE SIRIK SIRIM SIRMA SİMİT
            AHŞAP AKÇIL AKICI AKRAN AKREP ALACA ALARM ALBAY ALÇAK ALGIN ALICI ALTIN AMBAR ANLAM ANLIK ANMAK ARAMA ARDIÇ ARIZA ARMUT ARŞİV ASKER ASLAN ASTAR ATAMA ATLAS AYDIN AYRAN AYRIK AZLIK
            BADEM BAĞCI BAĞIL BAKIM BAKIR BAKIŞ BAKLA BALON BALTA BAMYA BANKA BARUT BASKI BAŞAT BAŞLI BAYAT BAYIR BEBEK BEDEN BEKÇİ BELDE BELGE BEYAZ BEYİN BİBER BİÇİM BİLEK BİLET BİLGİ BİLİM BİNİŞ BİRAZ BİTKİ BİTİM BİTİŞ BOĞAZ BOHÇA BOLCA BOMBA BORAN BOYUN BOYUT BOZUK BÖCEK BÖLGE BÖLÜM BÖREK BÖYLE BUCAK BUHAR BULUT BURMA BURUK BUZUL BÜKÜM BÜYÜK
            CADDE CAMCI CAMLI CANLI CEVAP CİHAN CİĞER CİVAR CONTA CÜMLE CÜSSE
            ÇADIR ÇAKAL ÇAKIL ÇAKMA ÇALGI ÇAMUR ÇANAK ÇANTA ÇAPAK ÇARIK ÇARŞI ÇATAL ÇATIK ÇAYIR ÇEKİÇ ÇEKİM ÇEKİŞ ÇELME ÇEMEN ÇEŞİT ÇEVİK ÇEVRE ÇEYİZ ÇIKAR ÇIKIK ÇIKIŞ ÇINAR ÇIRAK ÇİÇEK ÇİLEK ÇİZGİ ÇİZİM ÇİZİK ÇOCUK ÇORAP ÇORBA ÇÖREK ÇÖZÜM ÇUBUK ÇUKUR ÇÜRÜK
            DAMAK DAMAR DAMAT DAMLA DARBE DAVET DAVUL DAYAK DEĞER DEĞİL DEMET DEMİR DEMLİ DENGE DERGİ DEVİR DİKEN DİKİM DİKİŞ DİLİM DİNAR DİŞÇİ DİŞLİ DOĞAL DOĞRU DOĞUM DOKUZ DONUK DORUK DOSYA DÖKÜM DÖNEM DÖNÜŞ DUDAK DUVAR DUYAR DUYGU DÜĞÜM DÜĞÜN DÜMEN DÜNYA DÜŞÜK DÜZEN
            EKMEK ELMAS EMZİK ENDER ENGEL ERGEN ERKEN ERKEK ESMER ETKEN ETMEK EVRAK EYLÜL
            FAKAT FAKİR FAYDA FENER FERAH FIRIN FİDAN FİKİR FİLİZ FİYAT FİZİK FORMA FOSİL FUAYE
            GAMZE GARİP GAYET GEÇİM GEÇİŞ GENEL GENİŞ GEYİK GİRİŞ GİYİM GİZEM GİZLİ GÖÇER GÖĞÜS GÖLGE GÖNÜL GÖREV GÖRÜŞ GÖZCÜ GÖZLÜ GÜBRE GÜÇLÜ GÜLÜŞ GÜMÜŞ GÜNEŞ GÜZEL
            HABER HAFİF HAKEM HALAT HALKA HAMAK HAMAL HAMUR HANGİ HASTA HASAT HATIR HATTA HAVLU HAVUZ HAYAL HAYAT HAZIR HEDEF HELAL HEMEN HEVES HIRKA HİLAL HİSSE HİTAP HUZUR HÜCRE HÜKÜM HÜNER
            ISLAK ISLIK ISSIZ İBARE İÇERİ İDARE İDDİA İFADE İFLAS İHBAR İHLAL İKLİM İKRAM İLERİ İLETİ İLKEL İLMEK İNANÇ İNSAN İPLİK İRADE İŞLEM İŞLEV İŞLİK
            JAPON JİLET
            KADAR KADIN KADRO KAFES KAHVE KAKAO KALÇA KALIP KAMIŞ KANAL KANAT KANIT KANUN KAPAN KAPLI KARGA KARLI KASIR KASLI KATAR KATKI KATLI KAVAK KAVGA KAVUK KAVUN KAYGI KAYIP KAYIT KEBAP KEDER KEFAL KEFİL KELEK KEMAN KEMER KEMİK KENDİ KENAR KEPÇE KESİK KESİM KESİT KEYİF KILIF KINIK KIRIK KIRIM KISIM KISIR KIŞLA KIVAM KIYIM KIYMA KİBAR KİRAZ KİRLİ KİTAP KOÇAN KOLCU KOLLU KOLON KOMİK KOMŞU KONAK KONUK KOPUK KORKU KORNA KOVAN KOYUN KÖFTE KÖKEN KÖMÜR KÖPRÜ KÖYLÜ KURAL KURAK KURGU KURUL KURUŞ KUSUR KUTLU KUTUP KUYUM KÜÇÜK KÜFÜR KÜMES KÜREK KÜTLE
            LAMBA LİDER LİMAN LİMON LİSTE LOKMA LOKUM
            MACUN MADDE MADEN MAHAL MAKAM MAKAS MAKET MANTI MANAV MARUL MASAL MASKE MAYIS MEKAN MELEK MEYVE MEZAR MİMAR MİRAS MİZAH MODEL MODÜL MOTOR MÜDÜR MÜHÜR MÜZİK
            NADİR NAKİT NAMLU NASIL NAZİK NEFES NESİL NİCEL NİMET NİTEL NİYET NOKTA NOTER NÖBET
            OĞLAK OĞLAN OKUMA OLASI ORMAN ORTAK OYMAK ÖBÜRÜ ÖDEME ÖĞLEN ÖLÇEK ÖLÇÜM ÖNERİ ÖRNEK ÖZLEM ÖZGÜR ÖZLÜK
            PAMUK PARÇA PASTA PATEN PATİK PAYDA PAZAR PEMBE PERDE PİLAV PİLOT PLAKA POLİS POSTA POŞET PULCU PUSAT
            RADAR RADYO RAKAM RAKİP RAPOR RESİM RİTİM ROKET ROMAN RUJLU
            SAÇAK SAĞCI SAHİL SAHİP SAHNE SAKAL SAKAT SAKLI SALON SANAT SAPAN SARAY SARIK SARMA SAVCI SAYFA SAYGI SAYIM SAYIŞ SEBEP SEÇİM SEDEF SEFER SEHPA SELAM SEMER SEMİZ SENET SEPET SERAP SESLİ SEVAP SEYİR SICAK SIFAT SIFIR SIĞIR SINAV SINIF SINIR SIRLI SİLAH SİNEK SİNİR SİYAH SOFRA SOKAK SOKET SOLCU SOMUN SONUÇ SONRA SORGU SORUN SOYLU SÖKÜK SÖKÜM SÖZCÜ SÖZLÜ SUÇLU SULAK SULUK SUNUM SUSAM SÜREÇ SÜTÇÜ SÜTLÜ
            ŞAHİN ŞAKAK ŞARKI ŞEKER ŞEKİL ŞEHİR ŞEHİT ŞERİT ŞİFRE ŞİŞEK ŞÖFÖR ŞUBAT ŞURUP
            TAHTA TAKIM TAKİP TAMAM TAMİR TANIM TANIT TARLA TASMA TAŞÇI TAŞIT TATİL TAVAN TAVIR TAVUK TAYİN TEKER TEMEL TEMİZ TEMPO TENİS TERAS TERİM TERLİ TİLKİ TİPİK TOHUM TOKAT TOPAK TOPÇU TOPLU TORBA TOSUN TÖREN TÖVBE TUĞLA TUHAF TUTAM TUTKU TUZLU TÜFEK TÜNEL TÜREV TÜRLÜ TÜTÜN
            UĞRAŞ UNVAN UYARI UYGUN UZMAN ÜÇGEN ÜNLEM ÜSTÜN ÜTÜLÜ
            VAKİT VAPUR VARAK VASIF VATAN VERGİ VERİM VERİŞ VİRAJ VİTES VİZÖR VURGU
            YABAN YAĞIŞ YAĞLI YAKIM YAKIN YAKIT YALAK YALAN YAMAK YAMUK YANAK YANIT YAPAY YAPIM YAPIT YARIM YARIN YARIK YARMA YASLI YASSI YAŞAM YAŞLI YAVAN YAVRU YAZAR YAZGI YAZIK YAZIM YAZIT YAZMA YEDEK YELEK YEMEK YEMİŞ YENİK YEREL YERLİ YEŞİL YETKİ YIĞIN YILAN YILGI YILKI YİĞİT YOKSA YOLCU YOLLU YONCA YORUM YOSUN YÜKÜM YÜREK YÜZEY YÜZÜK
            ZAFER ZAHİR ZAMİR ZAYIF ZEMİN ZEHİR ZİHİN ZORLU ZÜPPE'
        ), -1, PREG_SPLIT_NO_EMPTY), true);
    }
    return $words;
}

function word_game_test_seed(string $day): string {
    $seeds = ['KABAK', 'KAPAK', 'KAYAK'];
    return $seeds[hexdec(substr(hash('sha256', $day), 0, 6)) % count($seeds)];
}

function word_game_test_validate_transition(array $history, string $input): string {
    $word = word_game_test_normalize($input);
    if (!preg_match('/\A[ABCÇDEFGĞHIİJKLMNOÖPRSŞTUÜVYZ]{5}\z/u', $word)) {
        throw new DomainException('Türkçe harflerden oluşan beş harfli bir kelime yazın.');
    }
    if (in_array($word, $history, true)) {
        throw new DomainException('Bu kelime bu oyunda zaten kullanıldı.');
    }
    $previous = preg_split('//u', $history[count($history) - 1], -1, PREG_SPLIT_NO_EMPTY);
    $letters = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
    $changed = 0;
    foreach ($previous as $i => $letter) {
        $changed += (int)($letter !== $letters[$i]);
    }
    if ($changed !== 1) {
        throw new DomainException('Harflerin yerini değiştirmeden yalnızca bir harfi değiştirin.');
    }
    return $word;
}

function word_game_test_validate(array $history, string $input): string {
    $word = word_game_test_validate_transition($history, $input);
    if (!isset(word_game_test_dictionary()[$word]) && !word_game_test_morphology_accepts($word)) {
        throw new DomainException('Bu kelime sözlükte tanınmadı. Lütfen başka bir kelime deneyin.');
    }
    return $word;
}

function word_game_test_morphology_accepts(string $word): bool {
    $dir = __DIR__ . '/../turkce-nlp-demo';
    $source = $dir . '/WordGameLookup.java';
    $jar = $dir . '/zemberek-full.jar';
    if (!is_readable($source) || !is_readable($jar)) {
        throw new RuntimeException('Word game morphology files are not readable');
    }
    $command = [
        '/usr/bin/timeout', '--kill-after=1s', '25s',
        '/usr/bin/java', '-XX:-UseBASE64Intrinsics', '-Xmx256m',
        '-Dfile.encoding=UTF-8', '-cp', $jar, $source, $word,
    ];
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $dir);
    if (!is_resource($process)) {
        throw new RuntimeException('Word game morphology process could not start');
    }
    $output = stream_get_contents($pipes[1], 65536);
    fclose($pipes[1]);
    $exit = proc_close($process);
    if ($exit !== 0 || !is_string($output) || !preg_match('/^WORD_GAME_(ACCEPTED|REJECTED)\r?$/m', $output, $matches)) {
        throw new RuntimeException('Word game morphology lookup failed with exit code ' . $exit);
    }
    return $matches[1] === 'ACCEPTED';
}

function word_game_test_lock(PDO $pdo): string {
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

function word_game_test_transaction(PDO $pdo, callable $work) {
    $pdo->beginTransaction();
    try {
        $result = $work();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function word_game_test_account(PDO $pdo, int $user_id, bool $lock = false): ?array {
    $stmt = $pdo->prepare('SELECT * FROM word_game_test_accounts WHERE user_id = ?' . ($lock ? word_game_test_lock($pdo) : ''));
    $stmt->execute([$user_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function word_game_test_game(PDO $pdo, int $user_id, string $day, bool $lock = false): ?array {
    $stmt = $pdo->prepare('SELECT * FROM word_game_test_games WHERE user_id = ? AND play_day = ?' . ($lock ? word_game_test_lock($pdo) : ''));
    $stmt->execute([$user_id, $day]);
    $game = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$game) {
        return null;
    }
    $game['words'] = json_decode($game['words_json'], true, 512, JSON_THROW_ON_ERROR);
    return $game;
}

function word_game_test_invite(PDO $pdo, string $token, string $day, int $user_id): array {
    if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
        throw new DomainException('Davet bağlantısı geçersiz.');
    }
    $stmt = $pdo->prepare('SELECT * FROM word_game_test_invites WHERE token = ?');
    $stmt->execute([$token]);
    $invite = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$invite || $invite['play_day'] !== $day) {
        throw new DomainException('Davet bulunamadı veya süresi doldu. Yeni bir davet isteyin.');
    }
    if ((int)$invite['inviter_id'] === $user_id) {
        throw new DomainException('Kendi davetinizi kabul edemezsiniz.');
    }
    if ($invite['recipient_id'] !== null && (int)$invite['recipient_id'] !== $user_id) {
        throw new DomainException('Bu davet başka bir kullanıcı için oluşturulmuş.');
    }
    return $invite;
}

function word_game_test_start(PDO $pdo, int $user_id, string $day, bool $admin, string $token = ''): void {
    word_game_test_transaction($pdo, function () use ($pdo, $user_id, $day, $admin, $token) {
        $invite = $token !== '' ? word_game_test_invite($pdo, $token, $day, $user_id) : null;
        $account = word_game_test_account($pdo, $user_id, true);
        if (!$account) {
            if (!$admin && !$invite) {
                throw new DomainException('Kapalı teste katılmak için bir davet gerekiyor.');
            }
            $stmt = $pdo->prepare('INSERT INTO word_game_test_accounts (user_id, referrer_id) VALUES (?, ?)');
            $stmt->execute([$user_id, $invite ? $invite['inviter_id'] : null]);
        }
        if (!word_game_test_game($pdo, $user_id, $day, true)) {
            $stmt = $pdo->prepare('INSERT INTO word_game_test_games (user_id, play_day, words_json) VALUES (?, ?, ?)');
            $stmt->execute([$user_id, $day, json_encode([word_game_test_seed($day)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        }
    });
}

function word_game_test_play(PDO $pdo, int $user_id, string $day, int $version, string $input, bool $finish = false): void {
    $validated = null;
    if (!$finish) {
        $snapshot = word_game_test_game($pdo, $user_id, $day);
        word_game_test_check_game($snapshot, $version);
        $validated = word_game_test_validate($snapshot['words'], $input);
    }
    word_game_test_transaction($pdo, function () use ($pdo, $user_id, $day, $version, $validated, $finish) {
        $account = word_game_test_account($pdo, $user_id, true);
        $game = word_game_test_game($pdo, $user_id, $day, true);
        if (!$account) {
            throw new DomainException('Önce bugünkü oyunu başlatın.');
        }
        word_game_test_check_game($game, $version);
        $words = $game['words'];
        if (!$finish) {
            $words[] = word_game_test_validate_transition($words, $validated);
        }
        $completed = count($words) === 11;
        $stmt = $pdo->prepare('UPDATE word_game_test_games SET words_json = ?, version = version + 1, finished = ? WHERE user_id = ? AND play_day = ?');
        $stmt->execute([json_encode($words, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), (int)($finish || $completed), $user_id, $day]);
        if (!$finish) {
            $stmt = $pdo->prepare('UPDATE word_game_test_accounts SET points = points + 10 WHERE user_id = ?');
            $stmt->execute([$user_id]);
        }
        if ($completed && !$account['first_completed']) {
            $stmt = $pdo->prepare('UPDATE word_game_test_accounts SET first_completed = 1 WHERE user_id = ?');
            $stmt->execute([$user_id]);
            if ($account['referrer_id'] !== null) {
                $referrer = word_game_test_account($pdo, (int)$account['referrer_id'], true);
                if (!$referrer) {
                    throw new RuntimeException('Word game referrer account missing');
                }
                $count = $referrer['bonus_day'] === $day ? (int)$referrer['bonus_count'] : 0;
                if ($count < 5) {
                    $stmt = $pdo->prepare('UPDATE word_game_test_accounts SET points = points + 20, bonus_day = ?, bonus_count = ? WHERE user_id = ?');
                    $stmt->execute([$day, $count + 1, $account['referrer_id']]);
                }
            }
        }
    });
}

function word_game_test_check_game(?array $game, int $version): void {
    if (!$game) {
        throw new DomainException('Önce bugünkü oyunu başlatın.');
    }
    if ((int)$game['version'] !== $version) {
        throw new DomainException('Oyun başka bir sekmede değişti. Güncel kelimeyle tekrar deneyin.');
    }
    if ($game['finished']) {
        throw new DomainException('Bugünkü oyun bitti. Yarın yeniden oynayabilirsiniz.');
    }
}

function word_game_test_create_invite(PDO $pdo, int $user_id, string $day, ?int $recipient_id, string $base_path): string {
    return word_game_test_transaction($pdo, function () use ($pdo, $user_id, $day, $recipient_id, $base_path) {
        if (!word_game_test_account($pdo, $user_id, true) || !word_game_test_game($pdo, $user_id, $day)) {
            throw new DomainException('Davet göndermeden önce bugünkü oyunu başlatın.');
        }
        if ($recipient_id === $user_id) {
            throw new DomainException('Kendinize davet gönderemezsiniz.');
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM word_game_test_invites WHERE inviter_id = ? AND play_day = ?');
        $stmt->execute([$user_id, $day]);
        if ((int)$stmt->fetchColumn() >= 10) {
            throw new DomainException('Bugün en fazla 10 davet oluşturabilirsiniz.');
        }
        $token = bin2hex(random_bytes(32));
        $stmt = $pdo->prepare('INSERT INTO word_game_test_invites (token, inviter_id, recipient_id, play_day) VALUES (?, ?, ?, ?)');
        $stmt->execute([$token, $user_id, $recipient_id, $day]);
        if ($recipient_id !== null) {
            $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, text, from_user_id, target_url) VALUES (?, 'system', ?, ?, ?)");
            $stmt->execute([$recipient_id, 'Beş Harf kapalı testine davet edildiniz. Davet bugün Türkiye saatiyle 23.59’a kadar geçerlidir.', $user_id, $base_path . '/word_game_test.php?invite=' . $token]);
        }
        return $token;
    });
}
