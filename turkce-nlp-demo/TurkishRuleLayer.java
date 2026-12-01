import zemberek.core.logging.Log;
import zemberek.core.turkish.PrimaryPos;
import zemberek.core.turkish.SecondaryPos;
import zemberek.morphology.TurkishMorphology;
import zemberek.morphology.analysis.SingleAnalysis;
import zemberek.morphology.generator.WordGenerator;
import zemberek.morphology.morphotactics.Morpheme;

import java.io.IOException;
import java.io.PrintStream;
import java.lang.reflect.Method;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.Paths;
import java.text.Normalizer;
import java.util.ArrayList;
import java.util.Collections;
import java.util.EnumMap;
import java.util.HashSet;
import java.util.LinkedHashMap;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.Set;
import java.util.function.BiFunction;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

/**
 * Deterministic Turkish rule layer for grammar-correction systems (no generative AI).
 *
 * <p>The layer targets four error families that a correction model (neural or rule based)
 * tends to leave behind:
 * <ol>
 *   <li>{@link Category#SUBJECT_VERB_AGREEMENT}: an indefinite singular subject
 *       ({@code herkes}, {@code kimse}, {@code hiçbiri}, {@code her öğrenci}, ...) takes a
 *       singular predicate: {@code herkes ... vermediler -> herkes ... vermedi}.</li>
 *   <li>{@link Category#CLITIC_SPACING}: the conjunction clitic {@code da/de} is written
 *       separately and never assimilates to {@code ta/te}:
 *       {@code sonrada -> sonra da}, {@code çokta -> çok da}.</li>
 *   <li>{@link Category#CONTEXTUAL_PUNCTUATION}: illegal punctuation after an indefinite
 *       subject or a conjunction: {@code Herkes; -> Herkes,}, {@code ki: bu -> ki bu}.</li>
 *   <li>{@link Category#SENTENCE_CAPITALIZATION}: a sentence that starts after a terminal
 *       period/question/exclamation mark starts with an uppercase letter (Turkish dotted
 *       {@code i -> İ}): {@code kalacaktı. şu an -> kalacaktı. Şu an}.</li>
 * </ol>
 *
 * <p>Three modules share the same compiled rules:
 * <ul>
 *   <li><b>A. {@link PostProcessor}</b> intercepts raw model output during inference and
 *       validation and rewrites only these four patterns.</li>
 *   <li><b>B. {@link DatasetAligner}</b> sanitizes training pairs before tokenization so the
 *       targets never teach the model the four mistakes, and reports pair alignment.</li>
 *   <li><b>C. {@link EvaluationGatekeeper}</b> aligns input/target/prediction, assigns target
 *       tokens to the four categories and computes a per-category character error rate.</li>
 * </ul>
 *
 * <p>Guarantee boundary: the rules are deterministic and idempotent, but they only rewrite
 * when their guards prove the pattern (morphology, word lists, abbreviation guards). They do
 * not promise linguistic perfection on arbitrary text; agreement repair additionally needs a
 * {@link TurkishMorphology} instance.
 *
 * <p>All regular expressions are compiled once as static fields; instances are thread safe
 * as long as the supplied {@link TurkishMorphology} is (Zemberek's is).
 *
 * <p>CLI (run from the directory holding the classes):
 * <pre>
 *   java -cp zemberek-full.jar:. TurkishRuleLayer postprocess [--in F] [--out F] [--no-morphology]
 *   java -cp zemberek-full.jar:. TurkishRuleLayer check       [--in F] [--no-morphology]
 *   java -cp zemberek-full.jar:. TurkishRuleLayer align       --in data.(tsv|jsonl) --out clean.(tsv|jsonl)
 *        [--report r.json] [--max-pair-cer 0.6] [--drop-misaligned] [--keep-duplicates]
 *   java -cp zemberek-full.jar:. TurkishRuleLayer evaluate    --in eval.(tsv|jsonl)
 *        [--model column|pipeline|input] [--postprocess] [--report r.json] [--flags f.tsv]
 *        [--raw-report raw.json]  (with --postprocess)
 *        [--max-category-cer 0] [--max-overall-cer 1] [--allow-violations]
 * </pre>
 */
public final class TurkishRuleLayer {

    /** Turkish locale for dotted/dotless i case mapping. */
    public static final Locale TR = Locale.forLanguageTag("tr");

    private TurkishRuleLayer() {
    }

    /** The four error families handled by the layer. */
    public enum Category {
        SUBJECT_VERB_AGREEMENT("agreement"),
        CLITIC_SPACING("clitic"),
        CONTEXTUAL_PUNCTUATION("punctuation"),
        SENTENCE_CAPITALIZATION("capitalization");

        /** Short stable key used in reports and CLI output. */
        public final String key;

        Category(String key) {
            this.key = key;
        }
    }

    /**
     * One rewrite performed by the post-processor.
     *
     * @param category error family
     * @param before   original span
     * @param after    replacement span
     */
    public record Edit(Category category, String before, String after) {
    }

    /**
     * Output of {@link PostProcessor#process(String)}.
     *
     * @param text  corrected text
     * @param edits rewrites in application order; empty when the text already conforms
     */
    public record Result(String text, List<Edit> edits) {
        /** @return true when at least one rule fired */
        public boolean changed() {
            return !edits.isEmpty();
        }
    }

    // ------------------------------------------------------------------------------------
    // Shared morphology helpers (also used by ZemberekSuggest)
    // ------------------------------------------------------------------------------------

    private static volatile TurkishMorphology sharedMorphology;

    /**
     * Lazily creates one process-wide {@link TurkishMorphology}; creation costs ~1-2 s, so
     * training/evaluation loops must reuse this instance instead of building their own.
     *
     * @return shared morphology
     */
    public static TurkishMorphology defaultMorphology() {
        TurkishMorphology morphology = sharedMorphology;
        if (morphology == null) {
            synchronized (TurkishRuleLayer.class) {
                morphology = sharedMorphology;
                if (morphology == null) {
                    Log.setError();
                    morphology = TurkishMorphology.createWithDefaults();
                    sharedMorphology = morphology;
                }
            }
        }
        return morphology;
    }

    /**
     * @param analysis Zemberek analysis
     * @return true for dictionary analyses that are not unknown/runtime/proper/abbreviation
     */
    public static boolean isRegularAnalysis(SingleAnalysis analysis) {
        SecondaryPos pos = analysis.getDictionaryItem().secondaryPos;
        return !analysis.isUnknown() && !analysis.isRuntime()
                && pos != SecondaryPos.ProperNoun && pos != SecondaryPos.Abbreviation;
    }

    /**
     * Person/number agreement of a finite verbal analysis, e.g. {@code A3pl} for
     * {@code ver+Neg+Past+A3pl}.
     *
     * @param analysis Zemberek analysis
     * @return agreement morpheme id of the last verbal group, or null when not finite
     */
    public static String finiteVerbPerson(SingleAnalysis analysis) {
        if (analysis.getPos() != PrimaryPos.Verb) {
            return null;
        }
        String person = null;
        for (Morpheme morpheme : analysis.getMorphemes()) {
            switch (morpheme.id) {
                case "Verb":
                    person = null;
                    break;
                case "A1sg": case "A2sg": case "A3sg": case "A1pl": case "A2pl": case "A3pl":
                    person = morpheme.id;
                    break;
                default:
                    break;
            }
        }
        return person;
    }

    /**
     * Finite persons a word can carry. Purely verbal readings win over nominal-copula readings
     * ({@code gelmişlerdi} = came, not "those who came" + copula).
     *
     * @param word       surface word
     * @param morphology analyzer
     * @return persons such as {@code A3pl}; empty when the word is not a finite predicate
     */
    public static Set<String> finitePersons(String word, TurkishMorphology morphology) {
        Set<String> persons = new HashSet<>();
        Set<String> verbalPersons = new HashSet<>();
        for (SingleAnalysis analysis : morphology.analyze(word)) {
            if (!isRegularAnalysis(analysis)) {
                continue;
            }
            String person = finiteVerbPerson(analysis);
            if (person == null) {
                continue;
            }
            persons.add(person);
            boolean verbal = analysis.getDictionaryItem().primaryPos == PrimaryPos.Verb;
            for (Morpheme morpheme : analysis.getMorphemes()) {
                if ("Noun".equals(morpheme.id) || "Adj".equals(morpheme.id)
                        || "Pron".equals(morpheme.id) || "Adv".equals(morpheme.id)) {
                    verbal = false;
                }
            }
            if (verbal) {
                verbalPersons.add(person);
            }
        }
        return verbalPersons.isEmpty() ? persons : verbalPersons;
    }

    /**
     * @param analysis Zemberek analysis
     * @return true for a regular noun/pronoun analysis in the (unmarked) nominative case
     */
    public static boolean isNominativeNominal(SingleAnalysis analysis) {
        if (!isRegularAnalysis(analysis)
                || (analysis.getPos() != PrimaryPos.Noun && analysis.getPos() != PrimaryPos.Pronoun)) {
            return false;
        }
        return !hasObliqueCase(analysis);
    }

    private static boolean hasObliqueCase(SingleAnalysis analysis) {
        for (SingleAnalysis.MorphemeData data : analysis.getLastGroup().getMorphemes()) {
            switch (data.morpheme.id) {
                case "Acc": case "Dat": case "Loc": case "Abl": case "Gen": case "Ins": case "Equ":
                    return true;
                default:
                    break;
            }
        }
        return false;
    }

    private static boolean lastGroupHas(SingleAnalysis analysis, String... ids) {
        for (SingleAnalysis.MorphemeData data : analysis.getLastGroup().getMorphemes()) {
            for (String id : ids) {
                if (id.equals(data.morpheme.id)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Turkish abbreviations that are written with a period but do not end a sentence. */
    private static final Set<String> ABBREVIATIONS = setOf(
            "vb", "vs", "bkz", "bk", "örn", "krş", "s", "sf", "sy", "no", "nu", "dr", "prof",
            "doç", "yrd", "av", "sn", "md", "mad", "vd", "age", "agm", "yy", "cad", "sok", "mah",
            "apt", "ltd", "şti", "hz", "tel", "çev", "haz", "yay", "alm", "ing", "fr", "lat",
            "yun", "uzm", "öğr", "gör", "arş", "müh", "dipl", "dk", "sa", "st", "mr", "mrs",
            "bşk", "gn", "gnl", "kur", "ord", "op", "ecz", "vb", "ss", "c", "nr", "ek", "fık");

    /**
     * @param letters letters immediately before a period, e.g. {@code vb} in {@code vb.}
     * @return true when the period belongs to a Turkish abbreviation
     */
    public static boolean isAbbreviation(String letters) {
        return letters != null && ABBREVIATIONS.contains(letters.toLowerCase(TR));
    }

    private static Set<String> setOf(String... values) {
        Set<String> set = new HashSet<>();
        Collections.addAll(set, values);
        return Collections.unmodifiableSet(set);
    }

    static String lower(String text) {
        return text.toLowerCase(TR);
    }

    static String upperFirst(String text) {
        if (text.isEmpty()) {
            return text;
        }
        int first = text.offsetByCodePoints(0, 1);
        return text.substring(0, first).toUpperCase(TR) + text.substring(first);
    }

    static boolean isAllUpper(String word) {
        boolean letters = false;
        for (int i = 0; i < word.length(); i++) {
            char ch = word.charAt(i);
            if (Character.isLetter(ch)) {
                letters = true;
                if (!Character.isUpperCase(ch)) {
                    return false;
                }
            }
        }
        return letters;
    }

    static boolean hasInnerUpper(String word) {
        for (int i = 1; i < word.length(); i++) {
            if (Character.isUpperCase(word.charAt(i))) {
                return true;
            }
        }
        return false;
    }

    /** Copies the casing style (lower, Capitalized, UPPER) of {@code original}. */
    static String preserveCase(String original, String replacement) {
        if (original.length() > 1 && isAllUpper(original)) {
            return replacement.toUpperCase(TR);
        }
        if (!original.isEmpty() && Character.isUpperCase(original.charAt(0))) {
            return upperFirst(replacement);
        }
        return replacement;
    }

    // ------------------------------------------------------------------------------------
    // Lexer and protected spans
    // ------------------------------------------------------------------------------------

    /** Token kinds produced by {@link #lex(String)}. */
    enum Kind { MASK, WORD, NUMBER, SPACE, PUNCT }

    /** Lexed token with its start offset in the lexed string. */
    record Tok(Kind kind, String text, int start) {
        int end() {
            return start + text.length();
        }
    }

    private static final char MASK_OPEN = '\uE000';
    private static final char MASK_CLOSE = '\uE001';
    private static final Pattern MASK_TOKEN = Pattern.compile("\uE000(\\d+)\uE001");

    private static final Pattern LEXER = Pattern.compile(
            "(\uE000\\d+\uE001)"
                    + "|([\\p{L}\\p{M}]+(?:['’][\\p{L}\\p{M}]+)*)"
                    + "|(\\d+(?:[.,:]\\d+)*)"
                    + "|(\\s+)"
                    + "|(\\.\\.\\.|[\\s\\S])");

    /** URLs, e-mails, bare domains and markdown images must never be rewritten. */
    private static final Pattern PROTECTED_SPAN = Pattern.compile(
            "(!\\[[^\\]\\n]*\\]\\([^)\\s]*\\))"
                    + "|((?i:https?://|www\\.)[^\\s<>\"]+)"
                    + "|([\\w.+-]+@[\\w-]+(?:\\.[\\w-]+)+)"
                    + "|((?<![\\p{L}\\d.@-])[\\p{L}\\d-]+(?:\\.[\\p{L}\\d-]+)*"
                    + "\\.(?i:com|net|org|edu|gov|tr|io|info|biz|co)(?:\\.(?i:tr))?"
                    + "(?![\\p{L}\\d-])(?:/[^\\s<>\"]*)?)");

    private static final Pattern TRAILING_URL_PUNCT = Pattern.compile("[.,;:!?)]+$");

    static List<Tok> lex(String text) {
        List<Tok> tokens = new ArrayList<>();
        Matcher matcher = LEXER.matcher(text);
        while (matcher.find()) {
            Kind kind = matcher.group(1) != null ? Kind.MASK
                    : matcher.group(2) != null ? Kind.WORD
                    : matcher.group(3) != null ? Kind.NUMBER
                    : matcher.group(4) != null ? Kind.SPACE
                    : Kind.PUNCT;
            tokens.add(new Tok(kind, matcher.group(), matcher.start()));
        }
        return tokens;
    }

    static String mask(String text, List<String> store) {
        Matcher matcher = PROTECTED_SPAN.matcher(text);
        StringBuilder out = new StringBuilder(text.length());
        int last = 0;
        while (matcher.find()) {
            String span = matcher.group();
            if (matcher.group(1) == null) {
                Matcher trailing = TRAILING_URL_PUNCT.matcher(span);
                if (trailing.find()) {
                    span = span.substring(0, trailing.start());
                }
            }
            if (span.isEmpty()) {
                continue;
            }
            out.append(text, last, matcher.start());
            out.append(MASK_OPEN).append(store.size()).append(MASK_CLOSE);
            store.add(span);
            last = matcher.start() + span.length();
        }
        out.append(text, last, text.length());
        return out.toString();
    }

    static String unmask(String text, List<String> store) {
        if (store.isEmpty() || text.indexOf(MASK_OPEN) < 0) {
            return text;
        }
        Matcher matcher = MASK_TOKEN.matcher(text);
        StringBuilder out = new StringBuilder(text.length());
        while (matcher.find()) {
            int index = Integer.parseInt(matcher.group(1));
            String span = index < store.size() ? store.get(index) : matcher.group();
            matcher.appendReplacement(out, Matcher.quoteReplacement(span));
        }
        matcher.appendTail(out);
        return out.toString();
    }

    // ------------------------------------------------------------------------------------
    // A. Post-processing correction engine
    // ------------------------------------------------------------------------------------

    /**
     * Post-processing correction engine. Apply it to every raw model output before it is
     * shown to a user or scored, e.g.
     * <pre>
     *   TurkishRuleLayer.PostProcessor engine = TurkishRuleLayer.PostProcessor.withDefaultMorphology();
     *   String delivered = engine.apply(modelOutput);
     * </pre>
     * Rules run in a fixed order (clitic, punctuation, agreement, capitalization) so later
     * rules see the cleaned tokens of earlier ones; the whole pass is idempotent.
     */
    public static final class PostProcessor {

        private static final Pattern WORD_SEPARATOR = Pattern.compile("[ \\t]+");
        private final TurkishMorphology morphology;

        /**
         * @param morphology analyzer used by clitic fallback and agreement; null disables
         *                   agreement and morphology-backed clitic detection
         */
        public PostProcessor(TurkishMorphology morphology) {
            this.morphology = morphology;
        }

        /** @return engine backed by {@link TurkishRuleLayer#defaultMorphology()} */
        public static PostProcessor withDefaultMorphology() {
            return new PostProcessor(defaultMorphology());
        }

        /**
         * Applies all four rule families.
         *
         * @param text raw model output (null is treated as empty)
         * @return corrected text plus the list of rewrites
         */
        public Result process(String text) {
            if (text == null || text.isEmpty()) {
                return new Result(text == null ? "" : text, List.of());
            }
            List<String> masks = new ArrayList<>();
            List<Edit> edits = new ArrayList<>();
            String work = mask(text, masks);
            work = fixCliticSpacing(work, edits);
            work = fixContextualPunctuation(work, edits);
            if (morphology != null) {
                work = fixIndefiniteSubjectAgreement(work, edits);
            }
            work = fixSentenceCapitalization(work, edits);
            if (edits.isEmpty()) {
                return new Result(text, List.of());
            }
            List<Edit> restored = new ArrayList<>(edits.size());
            for (Edit edit : edits) {
                restored.add(new Edit(edit.category(),
                        unmask(edit.before(), masks), unmask(edit.after(), masks)));
            }
            return new Result(unmask(work, masks), List.copyOf(restored));
        }

        /** @return corrected text only */
        public String apply(String text) {
            return process(text).text();
        }

        /**
         * Guarded rule violations still present in {@code text}; an empty result means
         * no supported pattern was detected, not that arbitrary Turkish text is correct.
         */
        public List<Edit> violations(String text) {
            return process(text).edits();
        }

        // --------------------------------------------------------------------------------
        // Rule 2: clitic da/de spacing
        // --------------------------------------------------------------------------------

        private static final Pattern CLITIC_CANDIDATE = Pattern.compile(
                "(?<![\\p{L}\\p{M}\\d'’])(\\p{L}{2,})([dDtT][aAeE])(?![\\p{L}\\p{M}\\d'’])");

        /**
         * Adverbs/conjunctions that are not used with a locative in running text, so
         * {@code host + da/de/ta/te} is always the separate clitic. Zemberek accepts many of
         * these glued forms as locatives ({@code sonrada}, {@code pekte}), hence the list.
         */
        private static final Set<String> CLITIC_HOSTS = setOf(
                "sonra", "önce", "şimdi", "yine", "gene", "belki", "daha", "hem", "ya", "ne",
                "pek", "hiç", "çok", "öyle", "böyle", "şöyle", "biraz", "nasıl", "ayrıca",
                "tabii", "tabi", "hâlâ", "zaten", "üstelik", "gerçekten", "aslında", "sadece",
                "bazen", "artık", "hatta", "yani", "oysa", "ancak", "hep", "henüz");

        private static final String BACK_VOWELS = "aıouâû";
        private static final String FRONT_VOWELS = "eiöüêî";
        private static final String VOICELESS = "pçtkfhsş";

        private String fixCliticSpacing(String text, List<Edit> edits) {
            Matcher matcher = CLITIC_CANDIDATE.matcher(text);
            StringBuilder out = null;
            int last = 0;
            while (matcher.find()) {
                String word = matcher.group();
                String host = matcher.group(1);
                String suffix = matcher.group(2);
                if (!isAllUpper(word) && hasInnerUpper(word)) {
                    continue;
                }
                String lowerHost = lower(host);
                char hostLast = lowerHost.charAt(lowerHost.length() - 1);
                char consonant = Character.toLowerCase(suffix.charAt(0));
                // Only voiceless finals can surface as t: çokta, but yata/ata are real words.
                if (consonant == 't' && VOICELESS.indexOf(hostLast) < 0) {
                    continue;
                }
                char harmony = lastVowel(lowerHost);
                if (harmony == 0) {
                    continue;
                }
                if (!CLITIC_HOSTS.contains(lowerHost) && !isUnknownGluedClitic(lower(word), lowerHost)) {
                    continue;
                }
                String clitic = BACK_VOWELS.indexOf(harmony) >= 0 ? "da" : "de";
                if (isAllUpper(word) && word.length() > 2) {
                    clitic = clitic.toUpperCase(TR);
                }
                String replacement = host + " " + clitic;
                if (out == null) {
                    out = new StringBuilder(text.length() + 8);
                }
                out.append(text, last, matcher.start()).append(replacement);
                last = matcher.end();
                edits.add(new Edit(Category.CLITIC_SPACING, word, replacement));
            }
            if (out == null) {
                return text;
            }
            out.append(text, last, text.length());
            return out.toString();
        }

        private static char lastVowel(String lowerWord) {
            for (int i = lowerWord.length() - 1; i >= 0; i--) {
                char ch = lowerWord.charAt(i);
                if (BACK_VOWELS.indexOf(ch) >= 0 || FRONT_VOWELS.indexOf(ch) >= 0) {
                    return ch;
                }
            }
            return 0;
        }

        /**
         * Morphology fallback for hosts outside {@link #CLITIC_HOSTS}: {@code evdede},
         * {@code bundanda}, {@code gerçektende}. The glued word must be unknown, the host must
         * be a dictionary word, and no locative spelling of the host may exist (so
         * {@code kitapda} stays for the spell checker: it is {@code kitapta}, not a clitic).
         */
        private boolean isUnknownGluedClitic(String lowerWord, String lowerHost) {
            if (morphology == null || lowerHost.length() < 2) {
                return false;
            }
            if (hasAnyAnalysis(lowerWord) || !hasRegularAnalysis(lowerHost)) {
                return false;
            }
            for (String locative : new String[] {"da", "de", "ta", "te"}) {
                if (hasAnyAnalysis(lowerHost + locative)) {
                    return false;
                }
            }
            return true;
        }

        private boolean hasAnyAnalysis(String word) {
            for (SingleAnalysis analysis : morphology.analyze(word)) {
                if (!analysis.isUnknown()) {
                    return true;
                }
            }
            return false;
        }

        private boolean hasRegularAnalysis(String word) {
            for (SingleAnalysis analysis : morphology.analyze(word)) {
                if (isRegularAnalysis(analysis)) {
                    return true;
                }
            }
            return false;
        }

        // --------------------------------------------------------------------------------
        // Rule 3: contextual punctuation
        // --------------------------------------------------------------------------------

        /** Start of a clause: text start or after terminal/clause punctuation or a quote. */
        private static final String CLAUSE_START =
                "(?:^|(?<=[.!?…;:\\n\"“«(])|(?<=[.!?…;:\\n\"“«(][ \\t]{1,3}))";

        private static final String INDEFINITE_SUBJECTS =
                "herkes|kimse|hiç[ \\t]+kimse|hiçbiri|herbiri|her[ \\t]+biri|hepsi|hepimiz"
                        + "|hepiniz|bazıları|birileri|birçoğu|çoğu";

        private static final String PERSONAL_PRONOUNS = "ben|sen|biz|siz|onlar";

        /** {@code Herkes; geldi -> Herkes, geldi}: a bare subject never ends a clause. */
        private static final Pattern SUBJECT_SEMICOLON = Pattern.compile(
                CLAUSE_START + "((?iu:" + INDEFINITE_SUBJECTS + "|" + PERSONAL_PRONOUNS + "))"
                        + "[ \\t]*;([ \\t]*)(?=\\p{L})");

        /**
         * Quantified subject + semicolon; the noun phrase is verified with morphology in
         * {@link #isQuantifiedSubjectPhrase(String)} so {@code Her şey yolunda;} survives.
         */
        private static final Pattern QUANTIFIED_SUBJECT_SEMICOLON = Pattern.compile(
                CLAUSE_START + "((?iu:her|birçok|birkaç|hiçbir|bazı)((?:[ \\t]+\\p{L}+){1,2}))"
                        + "[ \\t]*;([ \\t]*)(?=\\p{L})");

        /** {@code Herkes: geldi -> Herkes, geldi}; a colon is kept before quotes/capitals. */
        private static final Pattern SUBJECT_COLON = Pattern.compile(
                CLAUSE_START + "((?iu:" + INDEFINITE_SUBJECTS + "))[ \\t]*:([ \\t]*)(?=\\p{Ll})");

        /** {@code ki: bu iş -> ki bu iş}; {@code dedi ki: "Gel"} keeps the colon. */
        private static final Pattern CONJUNCTION_PUNCT = Pattern.compile(
                "(?<![\\p{L}\\p{M}\\d'’])((?iu:ki|ve|veya|yahut|ile|ama|fakat|lakin|hem))"
                        + "[ \\t]*[:;]+([ \\t]*)(?=\\p{Ll})");

        private String fixContextualPunctuation(String text, List<Edit> edits) {
            if (text.indexOf(';') < 0 && text.indexOf(':') < 0) {
                return text;
            }
            text = replaceSubjectPunct(SUBJECT_SEMICOLON, text, edits, false);
            text = replaceSubjectPunct(QUANTIFIED_SUBJECT_SEMICOLON, text, edits, true);
            text = replaceSubjectPunct(SUBJECT_COLON, text, edits, false);
            Matcher matcher = CONJUNCTION_PUNCT.matcher(text);
            StringBuilder out = null;
            int last = 0;
            while (matcher.find()) {
                String replacement = matcher.group(1) + " ";
                if (out == null) {
                    out = new StringBuilder(text.length());
                }
                out.append(text, last, matcher.start()).append(replacement);
                last = matcher.end();
                edits.add(new Edit(Category.CONTEXTUAL_PUNCTUATION, matcher.group(), replacement));
            }
            if (out == null) {
                return text;
            }
            out.append(text, last, text.length());
            return out.toString();
        }

        private String replaceSubjectPunct(
                Pattern pattern, String text, List<Edit> edits, boolean quantified
        ) {
            Matcher matcher = pattern.matcher(text);
            StringBuilder out = null;
            int last = 0;
            while (matcher.find()) {
                if (quantified && !isQuantifiedSubjectPhrase(matcher.group(2))) {
                    continue;
                }
                String space = matcher.group(quantified ? 3 : 2);
                String replacement = matcher.group(1) + "," + (space.isEmpty() ? " " : space);
                if (out == null) {
                    out = new StringBuilder(text.length() + 4);
                }
                out.append(text, last, matcher.start()).append(replacement);
                last = matcher.end();
                edits.add(new Edit(Category.CONTEXTUAL_PUNCTUATION, matcher.group(), replacement));
            }
            if (out == null) {
                return text;
            }
            out.append(text, last, text.length());
            return out.toString();
        }

        /**
         * Accepts {@code <noun>} or {@code <adjective> <noun>} where the head is a nominative
         * common noun ({@code Birçok arkadaşım}, {@code Birçok eski arkadaşım}). Rejects
         * predicates ({@code Her şey yolunda}, {@code Her şey hazır}). Without morphology only
         * a single word is accepted.
         */
        private boolean isQuantifiedSubjectPhrase(String tail) {
            String[] words = WORD_SEPARATOR.split(tail.trim());
            if (morphology == null) {
                return words.length == 1;
            }
            if (words.length == 2 && !hasPos(words[0], PrimaryPos.Adjective)) {
                return false;
            }
            String head = lower(words[words.length - 1]);
            if (TIME_NOUNS.contains(head)) {
                return false;
            }
            for (SingleAnalysis analysis : morphology.analyze(head)) {
                if (isNominativeNominal(analysis)
                        && analysis.getDictionaryItem().primaryPos == PrimaryPos.Noun
                        && analysis.getDictionaryItem().secondaryPos != SecondaryPos.Time) {
                    return true;
                }
            }
            return false;
        }

        private boolean hasPos(String word, PrimaryPos pos) {
            for (SingleAnalysis analysis : morphology.analyze(lower(word))) {
                if (isRegularAnalysis(analysis) && analysis.getDictionaryItem().primaryPos == pos) {
                    return true;
                }
            }
            return false;
        }

        // --------------------------------------------------------------------------------
        // Rule 1: indefinite subject -> singular predicate
        // --------------------------------------------------------------------------------

        private static final Pattern AGREEMENT_PREFILTER = Pattern.compile(
                "(?iu)(?<!\\p{L})(?:herkes|kimse|hiçbiri|herbiri|biri|birisi|her|birçok|birkaç|hiçbir)"
                        + "(?!\\p{L})");
        private static final Pattern PLURAL_PREFILTER = Pattern.compile("(?iu)\\p{L}l[ae]r");

        private static final Set<String> INDEFINITE_SINGULAR = setOf(
                "herkes", "kimse", "hiçbiri", "herbiri", "biri", "birisi");
        private static final Set<String> QUANTIFIERS = setOf("her", "birçok", "birkaç", "hiçbir");
        private static final Set<String> CLAUSE_CONJUNCTIONS = setOf("ve", "ile", "veya", "yahut", "ya");
        private static final Set<String> EXISTENTIALS = setOf("var", "yok", "değil");
        private static final Set<String> AGREEMENT_BOUNDARIES = setOf(
                ".", "!", "?", "…", "...", ";", ":", "\"", "“", "”", "«", "»", "‘", "’", "(", ")");

        /** Quantified time adverbials ({@code her gün}, {@code hiçbir zaman}) are not subjects. */
        static final Set<String> TIME_NOUNS = setOf(
                "zaman", "an", "gün", "gece", "sabah", "akşam", "öğle", "hafta", "ay", "yıl", "sene",
                "saat", "dakika", "saniye", "kez", "defa", "sefer", "dönem", "mevsim", "yaz", "kış");

        private static final Set<String> PLURAL_NUMBERS = setOf("A1pl", "A2pl", "A3pl");
        private static final Set<String> POSSESSIVES = setOf("P1sg", "P2sg", "P3sg", "P1pl", "P2pl", "P3pl");

        /**
         * Scans clauses left to right. An indefinite singular subject opens a scope that the
         * next finite predicate closes; when that predicate is unambiguously {@code A3pl} it
         * is regenerated as {@code A3sg} (tense/copula kept: aramıyorlardı -> aramıyordu).
         * Scopes reset at clause punctuation, coordinating conjunctions, existential
         * predicates and competing nominative subjects (pronouns, plural/possessive nouns,
         * proper names). Bare singular objects ({@code bilgi}, {@code sorumluluk}) do not
         * reset the scope: {@code Kimse bilgi vermediler -> Kimse bilgi vermedi}.
         */
        private String fixIndefiniteSubjectAgreement(String text, List<Edit> edits) {
            if (!AGREEMENT_PREFILTER.matcher(text).find() || !PLURAL_PREFILTER.matcher(text).find()) {
                return text;
            }
            List<Tok> tokens = lex(text);
            String[] replaced = new String[tokens.size()];
            boolean pending = false;
            boolean sentenceStart = true;
            for (int i = 0; i < tokens.size(); i++) {
                Tok tok = tokens.get(i);
                if (tok.kind() == Kind.SPACE) {
                    if (tok.text().indexOf('\n') >= 0) {
                        pending = false;
                        sentenceStart = true;
                    }
                    continue;
                }
                if (tok.kind() == Kind.PUNCT) {
                    if (AGREEMENT_BOUNDARIES.contains(tok.text())) {
                        pending = false;
                        sentenceStart = sentenceStart || ".!?…...".contains(tok.text());
                    }
                    continue;
                }
                if (tok.kind() != Kind.WORD) {
                    continue;
                }
                boolean firstWord = sentenceStart;
                sentenceStart = false;
                String word = tok.text();
                String lowerWord = lower(word);
                if (CLAUSE_CONJUNCTIONS.contains(lowerWord)) {
                    pending = false;
                    continue;
                }
                if (QUANTIFIERS.contains(lowerWord)) {
                    int head = quantifiedHead(tokens, i);
                    if (head >= 0) {
                        pending = true;
                        i = head;
                        continue;
                    }
                }
                WordFacts facts = inspect(word, firstWord);
                if (facts.nominative && INDEFINITE_SINGULAR.contains(lowerWord)) {
                    pending = true;
                    continue;
                }
                Set<String> persons = predicatePersons(word);
                if (!persons.isEmpty()) {
                    if (pending && persons.size() == 1 && persons.contains("A3pl")) {
                        String singular = singularizePredicate(word);
                        if (singular != null && !singular.equals(word)) {
                            replaced[i] = singular;
                            edits.add(new Edit(Category.SUBJECT_VERB_AGREEMENT, word, singular));
                        }
                    }
                    pending = false;
                } else if (facts.existential || facts.competingSubject) {
                    pending = false;
                }
            }
            StringBuilder out = new StringBuilder(text.length());
            for (int i = 0; i < tokens.size(); i++) {
                out.append(replaced[i] != null ? replaced[i] : tokens.get(i).text());
            }
            return out.toString();
        }

        /**
         * Finite persons that can close an agreement scope. Imperative readings of words that
         * are also nominals ({@code taşın} = taş+Gen vs. taşın+Imp) are ignored: an imperative
         * has a second-person subject and cannot be the predicate of {@code herkes}.
         */
        private Set<String> predicatePersons(String word) {
            Set<String> persons = finitePersons(word, morphology);
            if (persons.isEmpty()) {
                return persons;
            }
            boolean nominal = false;
            Set<String> nonImperative = new HashSet<>();
            for (SingleAnalysis analysis : morphology.analyze(word)) {
                if (!isRegularAnalysis(analysis)) {
                    continue;
                }
                PrimaryPos pos = analysis.getPos();
                nominal |= pos == PrimaryPos.Noun || pos == PrimaryPos.Adjective || pos == PrimaryPos.Pronoun;
                String person = finiteVerbPerson(analysis);
                if (person != null && !analysis.getMorphemes().stream().anyMatch(m -> "Imp".equals(m.id))) {
                    nonImperative.add(person);
                }
            }
            if (!nominal) {
                return persons;
            }
            nonImperative.retainAll(persons);
            return nonImperative;
        }

        /** Morphological facts about one word that drive the agreement scope. */
        private record WordFacts(boolean nominative, boolean existential, boolean competingSubject) {
        }

        private WordFacts inspect(String word, boolean firstWord) {
            boolean nominative = false;
            boolean pronoun = false;
            boolean nominativePronoun = false;
            boolean competingPronoun = false;
            boolean determiner = false;
            boolean oblique = false;
            boolean plural = false;
            boolean possessive = false;
            boolean properName = false;
            boolean existential = false;
            for (SingleAnalysis analysis : morphology.analyze(word)) {
                if (analysis.isUnknown()) {
                    continue;
                }
                if (analysis.getDictionaryItem().secondaryPos == SecondaryPos.ProperNoun
                        && !hasObliqueCase(analysis)) {
                    properName = true;
                }
                if (!isRegularAnalysis(analysis)) {
                    continue;
                }
                existential |= EXISTENTIALS.contains(lower(analysis.getDictionaryItem().lemma));
                determiner |= analysis.getDictionaryItem().primaryPos == PrimaryPos.Determiner;
                boolean nominal = analysis.getPos() == PrimaryPos.Noun
                        || analysis.getPos() == PrimaryPos.Pronoun;
                oblique |= nominal && hasObliqueCase(analysis);
                boolean nominativeHere = isNominativeNominal(analysis);
                nominative |= nominativeHere;
                if (analysis.getPos() == PrimaryPos.Pronoun) {
                    pronoun = true;
                    nominativePronoun |= nominativeHere;
                    SecondaryPos kind = analysis.getDictionaryItem().secondaryPos;
                    competingPronoun |= nominativeHere && (kind == SecondaryPos.PersonalPron
                            || kind == SecondaryPos.DemonstrativePron
                            || kind == SecondaryPos.QuantitivePron);
                } else if (nominativeHere) {
                    for (SingleAnalysis.MorphemeData data : analysis.getLastGroup().getMorphemes()) {
                        plural |= PLURAL_NUMBERS.contains(data.morpheme.id);
                        possessive |= POSSESSIVES.contains(data.morpheme.id);
                    }
                }
            }
            // Prefer beni=ben+Acc over the noun homograph ben+P3sg ("his mole").
            nominative = pronoun ? nominativePronoun : nominative;
            // A plural noun may be the real subject of an A3pl verb (arkadaşları geldiler) even
            // when it also reads as an object; a singular possessive must be unambiguous
            // (işi = iş+Acc is an object in "Herkes işi bitirdiler").
            boolean competing = !determiner && (pronoun ? competingPronoun : plural || (possessive && !oblique));
            if (!competing && properName && !firstWord && Character.isUpperCase(word.charAt(0))) {
                competing = true;
            }
            return new WordFacts(nominative, existential, competing);
        }

        private int quantifiedHead(List<Tok> tokens, int quantifier) {
            int words = 0;
            for (int i = quantifier + 1; i < tokens.size() && words < 4; i++) {
                Tok tok = tokens.get(i);
                if (tok.kind() == Kind.SPACE) {
                    if (tok.text().indexOf('\n') >= 0) {
                        return -1;
                    }
                    continue;
                }
                if (tok.kind() != Kind.WORD) {
                    return -1;
                }
                words++;
                boolean modifier = false;
                boolean singularHead = false;
                boolean timeNoun = TIME_NOUNS.contains(lower(tok.text()));
                for (SingleAnalysis analysis : morphology.analyze(tok.text())) {
                    if (!isRegularAnalysis(analysis)) {
                        continue;
                    }
                    modifier |= analysis.getPos() == PrimaryPos.Adjective
                            || analysis.getPos() == PrimaryPos.Determiner;
                    if (isNominativeNominal(analysis) && lastGroupHas(analysis, "A3sg")) {
                        singularHead = true;
                        timeNoun |= analysis.getDictionaryItem().secondaryPos == SecondaryPos.Time;
                    }
                }
                if (!modifier) {
                    return singularHead && !timeNoun ? i : -1;
                }
            }
            return -1;
        }

        private String singularizePredicate(String word) {
            Set<String> candidates = new LinkedHashSet<>();
            for (SingleAnalysis analysis : morphology.analyze(word)) {
                if (!isRegularAnalysis(analysis) || !"A3pl".equals(finiteVerbPerson(analysis))) {
                    continue;
                }
                List<String> ids = new ArrayList<>();
                for (Morpheme morpheme : analysis.getMorphemes()) {
                    ids.add(morpheme.id);
                }
                ids.remove(ids.lastIndexOf("A3pl"));
                int copula = ids.indexOf("Cop");
                ids.add(copula < 0 ? ids.size() : copula, "A3sg");
                for (WordGenerator.Result result : morphology.getWordGenerator().generate(
                        analysis.getDictionaryItem(), ids.toArray(new String[0]))) {
                    if ("A3sg".equals(finiteVerbPerson(result.analysis))) {
                        candidates.add(result.surface);
                    }
                }
            }
            return candidates.size() == 1 ? preserveCase(word, candidates.iterator().next()) : null;
        }

        // --------------------------------------------------------------------------------
        // Rule 4: sentence-boundary capitalization
        // --------------------------------------------------------------------------------

        private static final Pattern TEXT_START_LOWER = Pattern.compile(
                "^([\\s\"“«‘(\\[]*)(\\p{Ll})");
        private static final Pattern BOUNDARY_LOWER = Pattern.compile(
                "([.!?])(\\s+)([\"“«‘(\\[]*)(\\p{Ll})");
        private static final Pattern WORD_AT = Pattern.compile(
                "[\\p{L}\\p{M}]+(?:['’][\\p{L}\\p{M}]+)*");
        private static final Pattern ROMAN_NUMERAL = Pattern.compile("[IVXLCDM]+");

        /** {@code "Böyle olur mu?" dedi}: reporting verbs continue the sentence. */
        private static final Set<String> REPORTING_CONTINUERS = setOf(
                "dedi", "dedim", "dedik", "dedin", "dediniz", "dediler", "demiş", "demişti", "der",
                "derdi", "diye", "diyerek", "deyip", "deyince", "diyor", "diyordu", "denir", "dendi",
                "denildi", "sordu", "sordum", "sordular", "bağırdı", "fısıldadı", "seslendi", "haykırdı");

        private String fixSentenceCapitalization(String text, List<Edit> edits) {
            List<Integer> positions = new ArrayList<>();
            Matcher start = TEXT_START_LOWER.matcher(text);
            if (start.find() && capitalizable(text, start.start(2), true)) {
                positions.add(start.start(2));
            }
            Matcher matcher = BOUNDARY_LOWER.matcher(text);
            while (matcher.find()) {
                int mark = matcher.start(1);
                int letter = matcher.start(4);
                if (text.charAt(mark) == '.' && !isSentencePeriod(text, mark)) {
                    continue;
                }
                if (text.charAt(mark) != '.'
                        && REPORTING_CONTINUERS.contains(lower(wordAt(text, letter)))) {
                    continue;
                }
                if (capitalizable(text, letter, false)) {
                    positions.add(letter);
                }
            }
            if (positions.isEmpty()) {
                return text;
            }
            StringBuilder out = new StringBuilder(text.length() + positions.size());
            int last = 0;
            for (int position : positions) {
                String word = wordAt(text, position);
                String upper = upperFirst(word);
                out.append(text, last, position).append(upper);
                last = position + word.length();
                edits.add(new Edit(Category.SENTENCE_CAPITALIZATION, word, upper));
            }
            out.append(text, last, text.length());
            return out.toString();
        }

        private static String wordAt(String text, int position) {
            Matcher word = WORD_AT.matcher(text);
            word.region(position, text.length());
            return word.lookingAt() ? word.group() : text.substring(position, position + 1);
        }

        private static boolean capitalizable(String text, int position, boolean textStart) {
            String word = wordAt(text, position);
            if (hasInnerUpper(word)) {
                return false;
            }
            int after = position + word.length();
            // List markers such as "a) ..." or "b. ..." keep their case at the text start.
            return !(textStart && word.length() == 1 && after < text.length()
                    && (text.charAt(after) == ')' || text.charAt(after) == '.'));
        }

        /**
         * Distinguishes a sentence-final period from ellipses, ordinals ({@code 3. sınıf}),
         * roman numerals ({@code XX. yüzyıl}), initials and abbreviations ({@code vb. şeyler}).
         */
        static boolean isSentencePeriod(String text, int period) {
            if (period > 0 && text.charAt(period - 1) == '.') {
                return false;
            }
            int begin = period;
            while (begin > 0 && Character.isLetter(text.charAt(begin - 1))) {
                begin--;
            }
            if (begin == period) {
                return period == 0 || !Character.isDigit(text.charAt(period - 1));
            }
            String letters = text.substring(begin, period);
            if (letters.length() == 1 || isAbbreviation(letters)) {
                return false;
            }
            return !ROMAN_NUMERAL.matcher(letters).matches();
        }
    }

    // ------------------------------------------------------------------------------------
    // Alignment, classification and CER utilities (shared by B and C)
    // ------------------------------------------------------------------------------------

    private static final Pattern EVAL_TOKEN = Pattern.compile(
            "[\\p{L}\\p{M}\\d]+(?:['’][\\p{L}\\p{M}\\d]+)*|\\S");
    private static final Set<String> CLITIC_TOKENS = setOf("da", "de", "ta", "te");
    private static final Set<String> SOFT_PUNCT = setOf(",", ";", ":");
    private static final int MAX_ALIGNMENT_CELLS = 4_000_000;

    /** Token with character offsets in its source string. */
    record Span(String text, int start, int end) {
    }

    /** Non-equal aligned region: tokens {@code a[aStart,aEnd)} correspond to {@code b[bStart,bEnd)}. */
    record Hunk(int aStart, int aEnd, int bStart, int bEnd) {
    }

    /**
     * Token alignment of {@code a} (reference side) to {@code b}.
     *
     * @param hunks   non-equal regions (1:1 substitutions are split into separate hunks;
     *                pure insertions/deletions are widened by one neighbouring equal token)
     * @param ownerOf for every {@code b} token the {@code a} token that owns it (inserted
     *                tokens belong to the previous {@code a} token), -1 when {@code a} is empty
     */
    record Alignment(List<Hunk> hunks, int[] ownerOf) {
    }

    static List<Span> tokenize(String text) {
        List<Span> spans = new ArrayList<>();
        Matcher matcher = EVAL_TOKEN.matcher(text);
        while (matcher.find()) {
            spans.add(new Span(matcher.group(), matcher.start(), matcher.end()));
        }
        return spans;
    }

    static List<String> texts(List<Span> spans) {
        List<String> out = new ArrayList<>(spans.size());
        for (Span span : spans) {
            out.add(span.text());
        }
        return out;
    }

    /**
     * Unicode code-point Levenshtein distance (common prefix/suffix stripped first).
     *
     * @return minimum number of single-character insertions, deletions and substitutions
     */
    public static int charDistance(String a, String b) {
        int[] left = a.codePoints().toArray();
        int[] right = b.codePoints().toArray();
        int prefix = 0;
        int limit = Math.min(left.length, right.length);
        while (prefix < limit && left[prefix] == right[prefix]) {
            prefix++;
        }
        int suffix = 0;
        while (suffix < limit - prefix
                && left[left.length - 1 - suffix] == right[right.length - 1 - suffix]) {
            suffix++;
        }
        int n = left.length - prefix - suffix;
        int m = right.length - prefix - suffix;
        if (n == 0 || m == 0) {
            return Math.max(n, m);
        }
        int[] previous = new int[m + 1];
        int[] current = new int[m + 1];
        for (int j = 0; j <= m; j++) {
            previous[j] = j;
        }
        for (int i = 1; i <= n; i++) {
            current[0] = i;
            int xc = left[prefix + i - 1];
            for (int j = 1; j <= m; j++) {
                int substitution = previous[j - 1] + (xc == right[prefix + j - 1] ? 0 : 1);
                current[j] = Math.min(substitution, Math.min(previous[j], current[j - 1]) + 1);
            }
            int[] swap = previous;
            previous = current;
            current = swap;
        }
        return previous[m];
    }

    /**
     * Character error rate of {@code hypothesis} against {@code reference}.
     *
     * @return distance / reference length; 0 for two empty strings, 1 for empty reference
     */
    public static double cer(String reference, String hypothesis) {
        if (reference.isEmpty()) {
            return hypothesis.isEmpty() ? 0.0 : 1.0;
        }
        return (double) charDistance(reference, hypothesis) / characterCount(reference);
    }

    private static int characterCount(String text) {
        return text.codePointCount(0, text.length());
    }

    private static void requireFiniteNonNegative(String name, double value) {
        if (!Double.isFinite(value) || value < 0) {
            throw new IllegalArgumentException(name + " must be finite and non-negative");
        }
    }

    static Alignment align(List<String> a, List<String> b) {
        int n = a.size();
        int m = b.size();
        int prefix = 0;
        while (prefix < n && prefix < m && a.get(prefix).equals(b.get(prefix))) {
            prefix++;
        }
        int suffix = 0;
        while (suffix < n - prefix && suffix < m - prefix
                && a.get(n - 1 - suffix).equals(b.get(m - 1 - suffix))) {
            suffix++;
        }
        int rows = n - prefix - suffix;
        int cols = m - prefix - suffix;
        // Ops: 0 equal, 1 substitute, 2 delete (a only), 3 insert (b only).
        List<int[]> ops = new ArrayList<>(n + m);
        for (int i = 0; i < prefix; i++) {
            ops.add(new int[] {0});
        }
        if ((long) rows * cols > MAX_ALIGNMENT_CELLS) {
            int common = Math.min(rows, cols);
            for (int i = 0; i < common; i++) {
                ops.add(new int[] {1});
            }
            for (int i = common; i < rows; i++) {
                ops.add(new int[] {2});
            }
            for (int j = common; j < cols; j++) {
                ops.add(new int[] {3});
            }
            // Keep the oversized middle as one hunk.
            ops.subList(prefix, ops.size()).replaceAll(op -> op[0] == 1 ? new int[] {4} : op);
        } else {
            int[][] cost = new int[rows + 1][cols + 1];
            for (int i = 0; i <= rows; i++) {
                cost[i][0] = i;
            }
            for (int j = 0; j <= cols; j++) {
                cost[0][j] = j;
            }
            for (int i = 1; i <= rows; i++) {
                String ai = a.get(prefix + i - 1);
                for (int j = 1; j <= cols; j++) {
                    int diagonal = cost[i - 1][j - 1] + (ai.equals(b.get(prefix + j - 1)) ? 0 : 1);
                    cost[i][j] = Math.min(diagonal, Math.min(cost[i - 1][j], cost[i][j - 1]) + 1);
                }
            }
            List<int[]> middle = new ArrayList<>(rows + cols);
            int i = rows;
            int j = cols;
            while (i > 0 || j > 0) {
                if (i > 0 && j > 0 && a.get(prefix + i - 1).equals(b.get(prefix + j - 1))
                        && cost[i][j] == cost[i - 1][j - 1]) {
                    middle.add(new int[] {0});
                    i--;
                    j--;
                } else if (i > 0 && j > 0 && cost[i][j] == cost[i - 1][j - 1] + 1) {
                    middle.add(new int[] {1});
                    i--;
                    j--;
                } else if (i > 0 && cost[i][j] == cost[i - 1][j] + 1) {
                    middle.add(new int[] {2});
                    i--;
                } else {
                    middle.add(new int[] {3});
                    j--;
                }
            }
            Collections.reverse(middle);
            ops.addAll(middle);
        }
        for (int i = 0; i < suffix; i++) {
            ops.add(new int[] {0});
        }
        return buildAlignment(ops, n, m);
    }

    private static Alignment buildAlignment(List<int[]> ops, int n, int m) {
        int[] ownerOf = new int[m];
        List<Hunk> hunks = new ArrayList<>();
        int ai = 0;
        int bj = 0;
        int k = 0;
        while (k < ops.size()) {
            int op = ops.get(k)[0];
            if (op == 0) {
                ownerOf[bj] = ai;
                ai++;
                bj++;
                k++;
                continue;
            }
            int groupAStart = ai;
            int groupBStart = bj;
            boolean onlySubstitutions = true;
            while (k < ops.size() && ops.get(k)[0] != 0) {
                int current = ops.get(k)[0];
                if (current == 1 || current == 4) {
                    onlySubstitutions &= current == 1;
                    if (current == 1) {
                        hunks.add(new Hunk(ai, ai + 1, bj, bj + 1));
                    }
                    ownerOf[bj] = ai;
                    ai++;
                    bj++;
                } else if (current == 2) {
                    onlySubstitutions = false;
                    ai++;
                } else {
                    onlySubstitutions = false;
                    ownerOf[bj] = n == 0 ? -1 : Math.max(0, ai - 1);
                    bj++;
                }
                k++;
            }
            if (!onlySubstitutions) {
                while (!hunks.isEmpty() && hunks.get(hunks.size() - 1).aStart() >= groupAStart
                        && hunks.get(hunks.size() - 1).bStart() >= groupBStart) {
                    hunks.remove(hunks.size() - 1);
                }
                hunks.add(widen(new Hunk(groupAStart, ai, groupBStart, bj), n, m));
            }
        }
        return new Alignment(hunks, ownerOf);
    }

    private static Hunk widen(Hunk hunk, int n, int m) {
        if (hunk.aStart() < hunk.aEnd() && hunk.bStart() < hunk.bEnd()) {
            return hunk;
        }
        if (hunk.aStart() > 0 && hunk.bStart() > 0) {
            return new Hunk(hunk.aStart() - 1, hunk.aEnd(), hunk.bStart() - 1, hunk.bEnd());
        }
        if (hunk.aEnd() < n && hunk.bEnd() < m) {
            return new Hunk(hunk.aStart(), hunk.aEnd() + 1, hunk.bStart(), hunk.bEnd() + 1);
        }
        return hunk;
    }

    /**
     * Multi-label classification of one aligned difference.
     *
     * @param a          tokens on the reference side
     * @param b          tokens on the other side
     * @param morphology analyzer for agreement detection; null uses a suffix heuristic
     * @return categories explaining the difference (possibly empty)
     */
    public static Set<Category> classify(List<String> a, List<String> b, TurkishMorphology morphology) {
        Set<Category> categories = java.util.EnumSet.noneOf(Category.class);
        String joinedA = String.join(" ", a);
        String joinedB = String.join(" ", b);
        if (joinedA.equals(joinedB)) {
            return categories;
        }
        if (a.size() == b.size() && lower(joinedA).equals(lower(joinedB))) {
            categories.add(Category.SENTENCE_CAPITALIZATION);
        }
        List<String> restA = new ArrayList<>();
        List<String> restB = new ArrayList<>();
        StringBuilder punctA = new StringBuilder();
        StringBuilder punctB = new StringBuilder();
        splitSoftPunct(a, restA, punctA);
        splitSoftPunct(b, restB, punctB);
        if (restA.equals(restB) && !punctA.toString().equals(punctB.toString())) {
            categories.add(Category.CONTEXTUAL_PUNCTUATION);
        }
        if (a.size() != b.size()) {
            List<String> longer = a.size() > b.size() ? a : b;
            boolean hasClitic = false;
            for (String token : longer) {
                hasClitic |= CLITIC_TOKENS.contains(lower(token));
            }
            if (hasClitic && cliticCanon(String.join("", a)).equals(cliticCanon(String.join("", b)))) {
                categories.add(Category.CLITIC_SPACING);
            }
        }
        if (restA.size() == restB.size()) {
            int differing = 0;
            int index = -1;
            for (int i = 0; i < restA.size(); i++) {
                if (!lower(restA.get(i)).equals(lower(restB.get(i)))) {
                    differing++;
                    index = i;
                }
            }
            if (differing == 1 && isAgreementPair(restA.get(index), restB.get(index), morphology)) {
                categories.add(Category.SUBJECT_VERB_AGREEMENT);
            }
        }
        return categories;
    }

    private static void splitSoftPunct(List<String> tokens, List<String> rest, StringBuilder punct) {
        for (String token : tokens) {
            if (SOFT_PUNCT.contains(token)) {
                punct.append(token);
            } else {
                rest.add(token);
            }
        }
    }

    private static String cliticCanon(String text) {
        return lower(text).replace('t', 'd').replace('e', 'a');
    }

    private static String highVowelCanon(String text) {
        return lower(text).replace('ı', 'i').replace('u', 'i').replace('ü', 'i');
    }

    /**
     * True when one word is the {@code A3pl} and the other the {@code A3sg} form of the same
     * finite verb ({@code vermediler/vermedi}, {@code aramıyorlardı/aramıyordu}).
     */
    static boolean isAgreementPair(String x, String y, TurkishMorphology morphology) {
        if (morphology != null) {
            return sharesPersonLemma(x, y, morphology) || sharesPersonLemma(y, x, morphology);
        }
        String longer = x.length() > y.length() ? x : y;
        String shorter = longer == x ? y : x;
        String lowerLonger = lower(longer);
        for (String plural : new String[] {"lar", "ler"}) {
            int from = lowerLonger.indexOf(plural);
            while (from >= 0) {
                String stripped = lowerLonger.substring(0, from) + lowerLonger.substring(from + 3);
                if (highVowelCanon(stripped).equals(highVowelCanon(shorter))) {
                    return true;
                }
                from = lowerLonger.indexOf(plural, from + 1);
            }
        }
        return false;
    }

    private static boolean sharesPersonLemma(String plural, String singular, TurkishMorphology morphology) {
        Set<String> pluralLemmas = new HashSet<>();
        for (SingleAnalysis analysis : morphology.analyze(plural)) {
            if (isRegularAnalysis(analysis) && "A3pl".equals(finiteVerbPerson(analysis))) {
                pluralLemmas.add(analysis.getDictionaryItem().id);
            }
        }
        if (pluralLemmas.isEmpty()) {
            return false;
        }
        for (SingleAnalysis analysis : morphology.analyze(singular)) {
            if (isRegularAnalysis(analysis) && "A3sg".equals(finiteVerbPerson(analysis))
                    && pluralLemmas.contains(analysis.getDictionaryItem().id)) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------------------------
    // C. Evaluation gatekeeper
    // ------------------------------------------------------------------------------------

    /**
     * Strict validation gate for the four categories.
     *
     * <p>For every row (input, target, prediction):
     * <ol>
     *   <li>input→target is token-aligned; each gold hunk is classified, and the target tokens
     *       it covers become category tokens (what the model had to fix);</li>
     *   <li>target→prediction is token-aligned; each error hunk is classified, and its target
     *       tokens are added too (what the model broke or missed);</li>
     *   <li>{@code CER_c = Σ charDistance(targetSpan, predictionSpan) / Σ |targetSpan|} over
     *       the contiguous category-token runs, where the prediction span is the set of
     *       prediction tokens aligned to (owned by) the run;</li>
     *   <li>the post-processor is re-run on the prediction: any rule still firing (and not
     *       firing on the target) is a residual violation.</li>
     * </ol>
     * The gate passes when every category CER is within {@code maxCategoryCer}, there are no
     * residual violations (unless allowed) and the overall CER is within {@code maxOverallCer}.
     */
    public static final class EvaluationGatekeeper {

        /** One evaluation example. */
        public record Row(String input, String target, String prediction) {
        }

        /**
         * Metrics before and after A, plus the text actually scored after correction.
         * Raw metrics are retained even when deterministic repairs make validation pass.
         */
        public record ValidationResult(List<Row> correctedRows, Report raw, Report corrected) {
            public ValidationResult {
                correctedRows = List.copyOf(correctedRows);
            }
        }

        /** A rejected validation epoch/batch; reports remain available for logging. */
        public static final class ValidationFailure extends IllegalStateException {
            private final ValidationResult result;

            private ValidationFailure(ValidationResult result) {
                super("Validation rejected: " + String.join("; ", result.corrected().failures()));
                this.result = result;
            }

            /** @return raw and corrected metrics for the rejected outputs */
            public ValidationResult result() {
                return result;
            }
        }

        /** Something a reviewer should look at. */
        public record Flag(int row, String kind, Category category, String target, String prediction) {
        }

        /** Running totals for one category. */
        public static final class CategoryStats {
            int goldHunks;
            int errorHunks;
            long targetChars;
            long distance;
            int residualViolations;

            /** @return character error rate on category tokens (0 when no tokens were seen) */
            public double cer() {
                return targetChars == 0 ? 0.0 : (double) distance / targetChars;
            }

            /** @return category denominator in Unicode code points */
            public long targetCharacters() {
                return targetChars;
            }

            /** @return summed character edit distance for this category */
            public long characterErrors() {
                return distance;
            }

            /** @return number of detected rule violations in predictions */
            public int residualViolations() {
                return residualViolations;
            }
        }

        /** Aggregate result of {@link #evaluate(List)}. */
        public static final class Report {
            final Map<Category, CategoryStats> categories = new EnumMap<>(Category.class);
            final List<Flag> flags = new ArrayList<>();
            final List<String> failures = new ArrayList<>();
            int rows;
            int exactRows;
            int targetViolations;
            long targetChars;
            long distance;
            boolean passed;

            Report() {
                for (Category category : Category.values()) {
                    categories.put(category, new CategoryStats());
                }
            }

            /** @return true when every gate condition holds */
            public boolean passed() {
                return passed;
            }

            /** @return reasons the gate failed (empty when passed) */
            public List<String> failures() {
                return Collections.unmodifiableList(failures);
            }

            /** @return flagged hunks and residual violations */
            public List<Flag> flags() {
                return Collections.unmodifiableList(flags);
            }

            /** @return stats of one category */
            public CategoryStats stats(Category category) {
                return categories.get(category);
            }

            /** @return corpus-level character error rate */
            public double overallCer() {
                return targetChars == 0 ? 0.0 : (double) distance / targetChars;
            }

            /** @return pretty-printed JSON report */
            public String toJson() {
                StringBuilder json = new StringBuilder(512);
                json.append("{\n  \"passed\": ").append(passed)
                        .append(",\n  \"rows\": ").append(rows)
                        .append(",\n  \"exact_rows\": ").append(exactRows)
                        .append(",\n  \"overall_cer\": ").append(formatRate(overallCer()))
                        .append(",\n  \"target_rule_violations\": ").append(targetViolations)
                        .append(",\n  \"categories\": {");
                boolean first = true;
                for (Map.Entry<Category, CategoryStats> entry : categories.entrySet()) {
                    CategoryStats stats = entry.getValue();
                    json.append(first ? "\n" : ",\n").append("    ").append(jsonString(entry.getKey().key))
                            .append(": {\"gold_hunks\": ").append(stats.goldHunks)
                            .append(", \"error_hunks\": ").append(stats.errorHunks)
                            .append(", \"target_chars\": ").append(stats.targetChars)
                            .append(", \"char_errors\": ").append(stats.distance)
                            .append(", \"cer\": ").append(formatRate(stats.cer()))
                            .append(", \"residual_violations\": ").append(stats.residualViolations)
                            .append('}');
                    first = false;
                }
                json.append("\n  },\n  \"failures\": [");
                for (int i = 0; i < failures.size(); i++) {
                    json.append(i == 0 ? "" : ", ").append(jsonString(failures.get(i)));
                }
                json.append("],\n  \"flag_count\": ").append(flags.size()).append("\n}\n");
                return json.toString();
            }
        }

        private final PostProcessor engine;
        private final TurkishMorphology morphology;
        private final double maxCategoryCer;
        private final double maxOverallCer;
        private final boolean allowViolations;

        /**
         * @param engine          post-processor used for residual-violation checks
         * @param morphology      analyzer for agreement classification (nullable)
         * @param maxCategoryCer  per-category CER ceiling (0 = every category token exact)
         * @param maxOverallCer   corpus CER ceiling
         * @param allowViolations do not fail on residual rule violations
         */
        public EvaluationGatekeeper(PostProcessor engine, TurkishMorphology morphology,
                                    double maxCategoryCer, double maxOverallCer, boolean allowViolations) {
            requireFiniteNonNegative("maxCategoryCer", maxCategoryCer);
            requireFiniteNonNegative("maxOverallCer", maxOverallCer);
            this.engine = Objects.requireNonNull(engine, "engine");
            this.morphology = morphology;
            this.maxCategoryCer = maxCategoryCer;
            this.maxOverallCer = maxOverallCer;
            this.allowViolations = allowViolations;
        }

        /**
         * Validation lifecycle hook: call after model decoding and before metric logging
         * or checkpoint promotion. Targets must already be reviewed/aligned; this method
         * never repairs gold labels. Raw predictions are scored first, then A is applied
         * and the same configured gate is enforced on the delivered output.
         *
         * <p>For corpus CER, collect rows from all validation batches of one split and call
         * once at epoch end; do not average per-batch CERs. No model/trainer is created here.
         *
         * @param decodedRows input, gold target and raw decoded prediction for each example
         * @return raw and corrected metrics, with corrected text for downstream consumers
         * @throws ValidationFailure when corrected outputs fail the gate, targets contain
         *                           detected rule violations, or validation data is empty
         */
        public ValidationResult validateDecoded(List<Row> decodedRows) {
            List<Row> rawRows = List.copyOf(decodedRows);
            Report raw = evaluate(rawRows);
            List<Row> correctedRows = new ArrayList<>(rawRows.size());
            for (Row row : rawRows) {
                correctedRows.add(new Row(row.input(), row.target(), engine.apply(row.prediction())));
            }
            ValidationResult result = new ValidationResult(correctedRows, raw, evaluate(correctedRows));
            if (!result.corrected().passed()) {
                throw new ValidationFailure(result);
            }
            return result;
        }

        /**
         * Scores all rows and applies the gate.
         *
         * @param rows evaluation rows; a null prediction is scored as an empty string
         * @return report with per-category CER, flags and the pass/fail decision
         */
        public Report evaluate(List<Row> rows) {
            Report report = new Report();
            for (int r = 0; r < rows.size(); r++) {
                scoreRow(r + 1, rows.get(r), report);
            }
            report.rows = rows.size();
            if (rows.isEmpty()) {
                report.failures.add("validation dataset is empty");
            }
            if (report.targetViolations > 0) {
                report.failures.add("gold target rule violations: " + report.targetViolations
                        + " (review/align labels before validation)");
            }
            for (Map.Entry<Category, CategoryStats> entry : report.categories.entrySet()) {
                CategoryStats stats = entry.getValue();
                if (stats.targetChars > 0 && stats.cer() > maxCategoryCer + 1e-12) {
                    report.failures.add(entry.getKey().key + " CER " + formatRate(stats.cer())
                            + " > " + formatRate(maxCategoryCer));
                }
                if (!allowViolations && stats.residualViolations > 0) {
                    report.failures.add(entry.getKey().key + " residual violations: "
                            + stats.residualViolations);
                }
            }
            if (report.overallCer() > maxOverallCer + 1e-12) {
                report.failures.add("overall CER " + formatRate(report.overallCer())
                        + " > " + formatRate(maxOverallCer));
            }
            report.passed = report.failures.isEmpty();
            return report;
        }

        private void scoreRow(int rowNumber, Row row, Report report) {
            String input = row.input() == null ? "" : row.input();
            String target = row.target() == null ? "" : row.target();
            String prediction = row.prediction() == null ? "" : row.prediction();
            if (input.isBlank() || target.isBlank()) {
                report.failures.add("row " + rowNumber + " has an empty input or gold target");
            }
            if (prediction.isBlank()) {
                report.failures.add("row " + rowNumber + " has an empty prediction");
            }
            List<Span> inputTokens = tokenize(input);
            List<Span> targetTokens = tokenize(target);
            List<Span> predictionTokens = tokenize(prediction);
            List<String> inputTexts = texts(inputTokens);
            List<String> targetTexts = texts(targetTokens);
            List<String> predictionTexts = texts(predictionTokens);

            Map<Category, boolean[]> marks = new EnumMap<>(Category.class);
            for (Category category : Category.values()) {
                marks.put(category, new boolean[targetTokens.size()]);
            }
            for (Hunk hunk : align(inputTexts, targetTexts).hunks()) {
                for (Category category : classify(inputTexts.subList(hunk.aStart(), hunk.aEnd()),
                        targetTexts.subList(hunk.bStart(), hunk.bEnd()), morphology)) {
                    report.categories.get(category).goldHunks++;
                    java.util.Arrays.fill(marks.get(category), hunk.bStart(), hunk.bEnd(), true);
                }
            }
            Alignment errors = align(targetTexts, predictionTexts);
            for (Hunk hunk : errors.hunks()) {
                for (Category category : classify(targetTexts.subList(hunk.aStart(), hunk.aEnd()),
                        predictionTexts.subList(hunk.bStart(), hunk.bEnd()), morphology)) {
                    report.categories.get(category).errorHunks++;
                    java.util.Arrays.fill(marks.get(category), hunk.aStart(), hunk.aEnd(), true);
                    report.flags.add(new Flag(rowNumber, "error", category,
                            slice(target, targetTokens, hunk.aStart(), hunk.aEnd()),
                            slice(prediction, predictionTokens, hunk.bStart(), hunk.bEnd())));
                }
            }
            for (Map.Entry<Category, boolean[]> entry : marks.entrySet()) {
                accumulateCategory(report.categories.get(entry.getKey()), entry.getValue(),
                        target, targetTokens, prediction, predictionTokens, errors.ownerOf());
            }
            report.targetChars += characterCount(target);
            report.distance += charDistance(target, prediction);
            if (target.equals(prediction)) {
                report.exactRows++;
            }

            List<Edit> targetViolations = engine.violations(target);
            report.targetViolations += targetViolations.size();
            for (Edit violation : targetViolations) {
                report.flags.add(new Flag(rowNumber, "target_violation", violation.category(),
                        violation.before(), violation.after()));
            }
            List<Edit> remaining = new ArrayList<>(targetViolations);
            for (Edit violation : engine.violations(prediction)) {
                if (remaining.remove(violation)) {
                    continue;
                }
                report.categories.get(violation.category()).residualViolations++;
                report.flags.add(new Flag(rowNumber, "violation", violation.category(),
                        violation.after(), violation.before()));
            }
        }

        private static void accumulateCategory(CategoryStats stats, boolean[] marked, String target,
                                               List<Span> targetTokens, String prediction,
                                               List<Span> predictionTokens, int[] ownerOf) {
            int i = 0;
            while (i < marked.length) {
                if (!marked[i]) {
                    i++;
                    continue;
                }
                int start = i;
                while (i < marked.length && marked[i]) {
                    i++;
                }
                String targetSpan = slice(target, targetTokens, start, i);
                int first = -1;
                int last = -1;
                for (int j = 0; j < ownerOf.length; j++) {
                    if (ownerOf[j] >= start && ownerOf[j] < i) {
                        first = first < 0 ? j : first;
                        last = j;
                    }
                }
                String predictionSpan = first < 0 ? "" : slice(prediction, predictionTokens, first, last + 1);
                stats.targetChars += characterCount(targetSpan);
                stats.distance += charDistance(targetSpan, predictionSpan);
            }
        }

        private static String slice(String text, List<Span> tokens, int from, int to) {
            if (from >= to || from >= tokens.size()) {
                return "";
            }
            return text.substring(tokens.get(from).start(), tokens.get(Math.min(to, tokens.size()) - 1).end());
        }
    }

    static String formatRate(double value) {
        return String.format(Locale.ROOT, "%.6f", value);
    }

    static String jsonString(String value) {
        StringBuilder out = new StringBuilder(value.length() + 2).append('"');
        for (int i = 0; i < value.length(); i++) {
            char ch = value.charAt(i);
            switch (ch) {
                case '"': out.append("\\\""); break;
                case '\\': out.append("\\\\"); break;
                case '\n': out.append("\\n"); break;
                case '\r': out.append("\\r"); break;
                case '\t': out.append("\\t"); break;
                default:
                    if (ch < 0x20) {
                        out.append(String.format(Locale.ROOT, "\\u%04x", (int) ch));
                    } else {
                        out.append(ch);
                    }
            }
        }
        return out.append('"').toString();
    }

    // ------------------------------------------------------------------------------------
    // Dataset I/O (TSV and JSON Lines)
    // ------------------------------------------------------------------------------------

    /** Non-string JSON value kept verbatim (numbers, booleans, null, nested values). */
    record JsonRaw(String raw) {
    }

    static final List<String> INPUT_KEYS = List.of(
            "input", "source", "src", "original", "original_text", "text");
    static final List<String> TARGET_KEYS = List.of(
            "target", "tgt", "output", "corrected", "correction", "suggestion_text");
    static final List<String> PREDICTION_KEYS = List.of(
            "prediction", "pred", "hypothesis", "model_output", "suggestion_text");

    /**
     * Rows of a TSV or JSONL dataset. TSV columns default to {@code input, target,
     * prediction} unless the first line is a header naming a known input/target column.
     * TSV cells use the escapes {@code \n}, {@code \t} and {@code \\}.
     */
    static final class Dataset {
        private static final Pattern JSON_EXTENSION = Pattern.compile(".*\\.(jsonl|ndjson|json)$");
        private static final Pattern LINE_SEPARATOR = Pattern.compile("\r?\n");
        private static final Pattern CELL_SEPARATOR = Pattern.compile("\t");

        final boolean jsonl;
        final boolean tsvHeader;
        final List<String> columns;
        final List<Map<String, Object>> rows;
        final String inputKey;
        final String targetKey;
        final String predictionKey;

        Dataset(boolean jsonl, boolean tsvHeader, List<String> columns, List<Map<String, Object>> rows) {
            this.jsonl = jsonl;
            this.tsvHeader = tsvHeader;
            this.columns = columns;
            this.rows = rows;
            Set<String> keys = new LinkedHashSet<>(columns);
            for (Map<String, Object> row : rows) {
                keys.addAll(row.keySet());
            }
            this.inputKey = firstKey(keys, INPUT_KEYS, null);
            this.targetKey = firstKey(keys, TARGET_KEYS, inputKey);
            this.predictionKey = firstKey(keys, PREDICTION_KEYS, targetKey);
        }

        private static String firstKey(Set<String> keys, List<String> candidates, String exclude) {
            for (String candidate : candidates) {
                if (keys.contains(candidate) && !candidate.equals(exclude)) {
                    return candidate;
                }
            }
            return null;
        }

        static String text(Map<String, Object> row, String key) {
            if (key == null) {
                return null;
            }
            Object value = row.get(key);
            return value instanceof String ? (String) value : null;
        }

        static Dataset read(Path path, String format) throws IOException {
            if (format != null && !"tsv".equalsIgnoreCase(format) && !"jsonl".equalsIgnoreCase(format)) {
                throw new IllegalArgumentException("format must be tsv or jsonl");
            }
            String content = new String(Files.readAllBytes(path), StandardCharsets.UTF_8);
            if (content.startsWith("\uFEFF")) {
                content = content.substring(1);
            }
            boolean jsonl = format != null ? "jsonl".equalsIgnoreCase(format)
                    : JSON_EXTENSION.matcher(path.getFileName().toString().toLowerCase(Locale.ROOT)).matches();
            List<Map<String, Object>> rows = new ArrayList<>();
            String[] lines = LINE_SEPARATOR.split(content, -1);
            if (jsonl) {
                List<String> columns = new ArrayList<>();
                for (int i = 0; i < lines.length; i++) {
                    if (lines[i].isBlank()) {
                        continue;
                    }
                    try {
                        rows.add(parseJsonObject(lines[i]));
                    } catch (IllegalArgumentException e) {
                        throw new IOException(path + ":" + (i + 1) + ": " + e.getMessage(), e);
                    }
                }
                return new Dataset(true, false, columns, rows);
            }
            int first = 0;
            boolean header = false;
            List<String> columns = new ArrayList<>(List.of("input", "target", "prediction"));
            if (lines.length > 0) {
                List<String> cells = new ArrayList<>();
                for (String cell : CELL_SEPARATOR.split(lines[0], -1)) {
                    cells.add(cell.trim().toLowerCase(Locale.ROOT));
                }
                for (String cell : cells) {
                    header |= INPUT_KEYS.contains(cell) || TARGET_KEYS.contains(cell);
                }
                if (header) {
                    columns = cells;
                    first = 1;
                }
            }
            for (int i = first; i < lines.length; i++) {
                if (i == lines.length - 1 && lines[i].isEmpty()) {
                    break;
                }
                String[] cells = CELL_SEPARATOR.split(lines[i], -1);
                Map<String, Object> row = new LinkedHashMap<>();
                for (int c = 0; c < cells.length; c++) {
                    while (columns.size() <= c) {
                        columns.add("col" + (columns.size() + 1));
                    }
                    row.put(columns.get(c), unescapeTsv(cells[c]));
                }
                rows.add(row);
            }
            return new Dataset(false, header, columns, rows);
        }

        void write(Path path) throws IOException {
            StringBuilder out = new StringBuilder();
            if (jsonl) {
                for (Map<String, Object> row : rows) {
                    out.append(toJsonObject(row)).append('\n');
                }
            } else {
                int width = 0;
                for (Map<String, Object> row : rows) {
                    for (String key : row.keySet()) {
                        width = Math.max(width, columns.indexOf(key) + 1);
                    }
                }
                if (tsvHeader) {
                    out.append(String.join("\t", columns)).append('\n');
                    width = columns.size();
                }
                for (Map<String, Object> row : rows) {
                    List<String> cells = new ArrayList<>();
                    for (int c = 0; c < width; c++) {
                        Object value = row.get(columns.get(c));
                        cells.add(value == null ? "" : escapeTsv(String.valueOf(value)));
                    }
                    out.append(String.join("\t", cells)).append('\n');
                }
            }
            if (path.getParent() != null) {
                Files.createDirectories(path.getParent());
            }
            Files.write(path, out.toString().getBytes(StandardCharsets.UTF_8));
        }
    }

    static String unescapeTsv(String cell) {
        if (cell.indexOf('\\') < 0) {
            return cell;
        }
        StringBuilder out = new StringBuilder(cell.length());
        for (int i = 0; i < cell.length(); i++) {
            char ch = cell.charAt(i);
            if (ch == '\\' && i + 1 < cell.length()) {
                char next = cell.charAt(++i);
                out.append(next == 'n' ? '\n' : next == 't' ? '\t' : next == 'r' ? '\r' : next);
            } else {
                out.append(ch);
            }
        }
        return out.toString();
    }

    static String escapeTsv(String cell) {
        return cell.replace("\\", "\\\\").replace("\t", "\\t").replace("\r", "\\r").replace("\n", "\\n");
    }

    static Map<String, Object> parseJsonObject(String line) {
        JsonCursor cursor = new JsonCursor(line);
        Map<String, Object> object = new LinkedHashMap<>();
        cursor.skipSpace();
        cursor.expect('{');
        cursor.skipSpace();
        if (cursor.peek() == '}') {
            cursor.next();
        } else {
            while (true) {
                cursor.skipSpace();
                String key = cursor.string();
                cursor.skipSpace();
                cursor.expect(':');
                cursor.skipSpace();
                object.put(key, cursor.peek() == '"' ? cursor.string() : new JsonRaw(cursor.rawValue()));
                cursor.skipSpace();
                if (cursor.peek() == ',') {
                    cursor.next();
                    continue;
                }
                cursor.expect('}');
                break;
            }
        }
        cursor.skipSpace();
        if (!cursor.atEnd()) {
            throw new IllegalArgumentException("trailing data after JSON object");
        }
        return object;
    }

    static String toJsonObject(Map<String, Object> row) {
        StringBuilder out = new StringBuilder("{");
        boolean first = true;
        for (Map.Entry<String, Object> entry : row.entrySet()) {
            out.append(first ? "" : ", ").append(jsonString(entry.getKey())).append(": ");
            Object value = entry.getValue();
            out.append(value instanceof JsonRaw ? ((JsonRaw) value).raw()
                    : value == null ? "null" : jsonString(String.valueOf(value)));
            first = false;
        }
        return out.append('}').toString();
    }

    /** Minimal JSON reader: string values are decoded, everything else is kept raw. */
    private static final class JsonCursor {
        private final String text;
        private int position;

        JsonCursor(String text) {
            this.text = text;
        }

        boolean atEnd() {
            return position >= text.length();
        }

        char peek() {
            if (atEnd()) {
                throw new IllegalArgumentException("unexpected end of JSON");
            }
            return text.charAt(position);
        }

        char next() {
            char ch = peek();
            position++;
            return ch;
        }

        void skipSpace() {
            while (!atEnd() && Character.isWhitespace(text.charAt(position))) {
                position++;
            }
        }

        void expect(char expected) {
            char actual = next();
            if (actual != expected) {
                throw new IllegalArgumentException("expected '" + expected + "' at " + (position - 1));
            }
        }

        String string() {
            expect('"');
            StringBuilder out = new StringBuilder();
            while (true) {
                char ch = next();
                if (ch == '"') {
                    return out.toString();
                }
                if (ch != '\\') {
                    out.append(ch);
                    continue;
                }
                char escape = next();
                switch (escape) {
                    case 'n': out.append('\n'); break;
                    case 't': out.append('\t'); break;
                    case 'r': out.append('\r'); break;
                    case 'b': out.append('\b'); break;
                    case 'f': out.append('\f'); break;
                    case 'u':
                        if (position + 4 > text.length()) {
                            throw new IllegalArgumentException("bad \\u escape");
                        }
                        out.append((char) Integer.parseInt(text.substring(position, position + 4), 16));
                        position += 4;
                        break;
                    default: out.append(escape);
                }
            }
        }

        String rawValue() {
            int start = position;
            int depth = 0;
            while (!atEnd()) {
                char ch = text.charAt(position);
                if (ch == '"') {
                    string();
                    continue;
                }
                if (ch == '{' || ch == '[') {
                    depth++;
                } else if (ch == '}' || ch == ']') {
                    if (depth == 0) {
                        break;
                    }
                    depth--;
                } else if (ch == ',' && depth == 0) {
                    break;
                }
                position++;
            }
            String raw = text.substring(start, position).trim();
            if (raw.isEmpty()) {
                throw new IllegalArgumentException("missing JSON value at " + start);
            }
            return raw;
        }
    }

    // ------------------------------------------------------------------------------------
    // B. Data alignment & preprocessing
    // ------------------------------------------------------------------------------------

    /**
     * Prepares fine-tuning pairs before tokenization.
     *
     * <ul>
     *   <li>Inputs: Unicode NFC, CRLF→LF, zero-width/soft-hyphen removal, NBSP→space,
     *       horizontal whitespace collapse, trim. Grammar errors are deliberately kept: they
     *       are the training signal.</li>
     *   <li>Targets: the same normalization plus punctuation spacing and the
     *       {@link PostProcessor}, so gold labels never contain the four error patterns
     *       (label noise such as {@code Herkes;} or {@code sonrada} in a target is fixed).</li>
     *   <li>Pairs: exact duplicates and empty rows are dropped; pairs whose CER exceeds
     *       {@code maxPairCer} are flagged as probably misaligned (and dropped on request).</li>
     * </ul>
     */
    public static final class DatasetAligner {

        private static final Pattern ZERO_WIDTH = Pattern.compile("[\\u200B-\\u200D\\u2060\\uFEFF\\u00AD]");
        private static final Pattern NBSP = Pattern.compile("[\\u00A0\\u2007\\u202F]");
        private static final Pattern HORIZONTAL_SPACE = Pattern.compile("[ \\t\\x0B\\f]+");
        private static final Pattern SPACE_AROUND_NEWLINE = Pattern.compile(" ?\\n ?");
        private static final Pattern SPACE_BEFORE_PUNCT = Pattern.compile(" +([,;:.!?])(?!\\.)");
        private static final Pattern MISSING_SPACE_AFTER = Pattern.compile("([,;])(?=\\p{L})");

        /** One source/target pair, kept together through filtering and tokenization. */
        public record Pair(String input, String target) {
        }

        /**
         * Output of the pre-tokenization lifecycle hook. Pair and encoded-example indices
         * correspond exactly; dropped records never reach the tokenizer.
         */
        public record PreparedTraining<T>(List<Pair> pairs, List<T> examples, Report alignment) {
            public PreparedTraining {
                pairs = List.copyOf(pairs);
                examples = List.copyOf(examples);
            }
        }

        /** Alignment statistics written as the JSON report. */
        public static final class Report {
            int read;
            int written;
            int droppedEmpty;
            int droppedDuplicates;
            int flaggedMisaligned;
            int droppedMisaligned;
            int identityPairs;
            int targetsChanged;
            double pairCerSum;
            final Map<Category, Integer> inputSignals = new EnumMap<>(Category.class);
            final Map<Category, Integer> goldCoverage = new EnumMap<>(Category.class);
            final Map<Category, Integer> targetFixes = new EnumMap<>(Category.class);
            final List<String> misaligned = new ArrayList<>();

            /** @return pretty-printed JSON report */
            public String toJson() {
                StringBuilder json = new StringBuilder(512);
                json.append("{\n  \"rows_read\": ").append(read)
                        .append(",\n  \"rows_written\": ").append(written)
                        .append(",\n  \"dropped_empty\": ").append(droppedEmpty)
                        .append(",\n  \"dropped_duplicates\": ").append(droppedDuplicates)
                        .append(",\n  \"flagged_misaligned\": ").append(flaggedMisaligned)
                        .append(",\n  \"dropped_misaligned\": ").append(droppedMisaligned)
                        .append(",\n  \"identity_pairs\": ").append(identityPairs)
                        .append(",\n  \"targets_changed\": ").append(targetsChanged)
                        .append(",\n  \"mean_pair_cer\": ")
                        .append(formatRate(written == 0 ? 0.0 : pairCerSum / written));
                appendCounts(json, "input_signals", inputSignals);
                appendCounts(json, "gold_coverage", goldCoverage);
                appendCounts(json, "target_label_fixes", targetFixes);
                json.append(",\n  \"misaligned_rows\": [");
                for (int i = 0; i < misaligned.size(); i++) {
                    json.append(i == 0 ? "" : ", ").append(jsonString(misaligned.get(i)));
                }
                return json.append("]\n}\n").toString();
            }

            private static void appendCounts(StringBuilder json, String name, Map<Category, Integer> counts) {
                json.append(",\n  ").append(jsonString(name)).append(": {");
                boolean first = true;
                for (Category category : Category.values()) {
                    json.append(first ? "" : ", ").append(jsonString(category.key)).append(": ")
                            .append(counts.getOrDefault(category, 0));
                    first = false;
                }
                json.append('}');
            }
        }

        private final PostProcessor engine;
        private final TurkishMorphology morphology;
        private final double maxPairCer;
        private final boolean dropMisaligned;
        private final boolean keepDuplicates;

        /**
         * @param engine         post-processor applied to targets
         * @param morphology     analyzer for gold-hunk classification (nullable)
         * @param maxPairCer     CER(target, input) above which a pair is flagged
         * @param dropMisaligned drop flagged pairs instead of only reporting them
         * @param keepDuplicates keep exact duplicate pairs
         */
        public DatasetAligner(PostProcessor engine, TurkishMorphology morphology, double maxPairCer,
                              boolean dropMisaligned, boolean keepDuplicates) {
            requireFiniteNonNegative("maxPairCer", maxPairCer);
            this.engine = Objects.requireNonNull(engine, "engine");
            this.morphology = morphology;
            this.maxPairCer = maxPairCer;
            this.dropMisaligned = dropMisaligned;
            this.keepDuplicates = keepDuplicates;
        }

        /**
         * Reads and aligns one TSV/JSONL dataset split before invoking the supplied model
         * tokenizer. Invoke once per split, before building token caches or training batches.
         * The callback must encode the two supplied strings as a single paired example.
         *
         * @param path training/validation split with the same columns accepted by the CLI
         * @param format {@code tsv}, {@code jsonl}, or null to infer from the filename
         * @param tokenizer model-specific input/target encoder (not Zemberek's tokenizer)
         * @return encoded examples, aligned text pairs and an alignment report
         * @throws IOException when the input cannot be read
         * @throws IllegalArgumentException if no usable rows remain, alignment flags are
         *                                  unresolved, or corrected targets still violate rules
         */
        public <T> PreparedTraining<T> prepareTraining(
                Path path, String format, BiFunction<String, String, T> tokenizer) throws IOException {
            return prepareTraining(Dataset.read(path, format), tokenizer);
        }

        /** In-memory equivalent for a framework's dataset loader, before tokenization. */
        public <T> PreparedTraining<T> prepareTraining(
                List<Pair> pairs, BiFunction<String, String, T> tokenizer) {
            List<Map<String, Object>> rows = new ArrayList<>(pairs.size());
            for (Pair pair : pairs) {
                Objects.requireNonNull(pair, "training pair");
                Map<String, Object> row = new LinkedHashMap<>();
                row.put("input", pair.input());
                row.put("target", pair.target());
                rows.add(row);
            }
            return prepareTraining(new Dataset(false, true, List.of("input", "target"), rows), tokenizer);
        }

        private <T> PreparedTraining<T> prepareTraining(
                Dataset dataset, BiFunction<String, String, T> tokenizer) {
            Objects.requireNonNull(tokenizer, "tokenizer");
            Report report = align(dataset);
            if (report.written == 0 || report.flaggedMisaligned > report.droppedMisaligned) {
                throw new IllegalArgumentException(
                        "Training preparation requires usable rows and no unresolved alignment flags: "
                                + report.toJson());
            }
            List<Pair> pairs = new ArrayList<>(dataset.rows.size());
            for (Map<String, Object> row : dataset.rows) {
                Pair pair = new Pair(Dataset.text(row, dataset.inputKey), Dataset.text(row, dataset.targetKey));
                if (!engine.violations(pair.target()).isEmpty()) {
                    throw new IllegalArgumentException(
                            "Prepared target at row " + (pairs.size() + 1) + " still violates correction rules");
                }
                pairs.add(pair);
            }
            // Finish validation/filtering of the entire split before any encoding side effect.
            List<T> examples = new ArrayList<>(pairs.size());
            for (Pair pair : pairs) {
                T example = tokenizer.apply(pair.input(), pair.target());
                if (example == null) {
                    throw new IllegalArgumentException(
                            "Tokenizer returned null for prepared row " + (examples.size() + 1));
                }
                examples.add(example);
            }
            return new PreparedTraining<>(pairs, examples, report);
        }

        /** Invisible-noise normalization shared by inputs and targets. */
        public static String sanitizeInput(String text) {
            if (text == null) {
                return "";
            }
            String out = Normalizer.normalize(text, Normalizer.Form.NFC);
            out = out.replace("\r\n", "\n").replace('\r', '\n');
            out = ZERO_WIDTH.matcher(out).replaceAll("");
            out = NBSP.matcher(out).replaceAll(" ");
            out = HORIZONTAL_SPACE.matcher(out).replaceAll(" ");
            out = SPACE_AROUND_NEWLINE.matcher(out).replaceAll("\n");
            return out.strip();
        }

        /**
         * Normalizes a gold target and removes the four error patterns from it.
         *
         * @param text  raw target
         * @param fixes receives the rule edits applied (label-noise fixes); may be null
         * @return sanitized target
         */
        public String sanitizeTarget(String text, List<Edit> fixes) {
            String out = sanitizeInput(text);
            out = SPACE_BEFORE_PUNCT.matcher(out).replaceAll("$1");
            out = MISSING_SPACE_AFTER.matcher(out).replaceAll("$1 ");
            Result result = engine.process(out);
            if (fixes != null) {
                fixes.addAll(result.edits());
            }
            return result.text();
        }

        /**
         * Sanitizes every row in place and drops empty, duplicate and (optionally)
         * misaligned rows.
         */
        Report align(Dataset dataset) {
            if (dataset.inputKey == null || dataset.targetKey == null) {
                throw new IllegalArgumentException("dataset needs an input column " + INPUT_KEYS
                        + " and a target column " + TARGET_KEYS);
            }
            Report report = new Report();
            Set<String> seen = new HashSet<>();
            List<Map<String, Object>> kept = new ArrayList<>();
            int rowNumber = 0;
            for (Map<String, Object> row : dataset.rows) {
                rowNumber++;
                report.read++;
                String rawInput = Dataset.text(row, dataset.inputKey);
                String rawTarget = Dataset.text(row, dataset.targetKey);
                String input = sanitizeInput(rawInput);
                List<Edit> fixes = new ArrayList<>();
                String target = sanitizeTarget(rawTarget, fixes);
                if (input.isEmpty() || target.isEmpty()) {
                    report.droppedEmpty++;
                    continue;
                }
                if (!keepDuplicates && !seen.add(input + '\u0000' + target)) {
                    report.droppedDuplicates++;
                    continue;
                }
                double pairCer = cer(target, input);
                if (pairCer > maxPairCer) {
                    report.flaggedMisaligned++;
                    report.misaligned.add("row " + rowNumber + " cer=" + formatRate(pairCer));
                    if (dropMisaligned) {
                        report.droppedMisaligned++;
                        continue;
                    }
                }
                if (!target.equals(sanitizeInput(rawTarget))) {
                    report.targetsChanged++;
                }
                for (Edit fix : fixes) {
                    report.targetFixes.merge(fix.category(), 1, Integer::sum);
                }
                for (Edit signal : engine.violations(input)) {
                    report.inputSignals.merge(signal.category(), 1, Integer::sum);
                }
                List<String> inputTokens = texts(tokenize(input));
                List<String> targetTokens = texts(tokenize(target));
                for (Hunk hunk : TurkishRuleLayer.align(inputTokens, targetTokens).hunks()) {
                    for (Category category : classify(inputTokens.subList(hunk.aStart(), hunk.aEnd()),
                            targetTokens.subList(hunk.bStart(), hunk.bEnd()), morphology)) {
                        report.goldCoverage.merge(category, 1, Integer::sum);
                    }
                }
                if (input.equals(target)) {
                    report.identityPairs++;
                }
                report.pairCerSum += pairCer;
                row.put(dataset.inputKey, input);
                row.put(dataset.targetKey, target);
                kept.add(row);
            }
            dataset.rows.clear();
            dataset.rows.addAll(kept);
            report.written = kept.size();
            return report;
        }
    }

    // ------------------------------------------------------------------------------------
    // CLI
    // ------------------------------------------------------------------------------------

    private static final Set<String> SWITCHES = setOf(
            "--no-morphology", "--drop-misaligned", "--keep-duplicates", "--postprocess",
            "--allow-violations", "--help");

    /**
     * Command-line entry point; see the class documentation for usage.
     * Exit codes: 0 success / gate passed, 1 violations found / gate failed, 2 usage error.
     */
    public static void main(String[] args) throws Exception {
        PrintStream out = new PrintStream(new java.io.FileOutputStream(java.io.FileDescriptor.out),
                true, StandardCharsets.UTF_8);
        PrintStream err = new PrintStream(new java.io.FileOutputStream(java.io.FileDescriptor.err),
                true, StandardCharsets.UTF_8);
        Map<String, String> options;
        try {
            options = parseOptions(args);
        } catch (IllegalArgumentException e) {
            err.println(e.getMessage());
            usage(err);
            System.exit(2);
            return;
        }
        String command = args.length == 0 ? "" : args[0];
        if (options.containsKey("--help") || command.isEmpty()) {
            usage(command.isEmpty() ? err : out);
            System.exit(command.isEmpty() ? 2 : 0);
            return;
        }
        Log.setError();
        TurkishMorphology morphology = options.containsKey("--no-morphology") ? null : defaultMorphology();
        PostProcessor engine = new PostProcessor(morphology);
        int status;
        try {
            switch (command) {
                case "postprocess":
                    status = runPostprocess(engine, options, out);
                    break;
                case "check":
                    status = runCheck(engine, options, out);
                    break;
                case "align":
                    status = runAlign(engine, morphology, options, out, err);
                    break;
                case "evaluate":
                    status = runEvaluate(engine, morphology, options, out, err);
                    break;
                default:
                    err.println("unknown command: " + command);
                    usage(err);
                    status = 2;
            }
        } catch (IllegalArgumentException e) {
            err.println(e.getMessage());
            status = 2;
        }
        out.flush();
        System.exit(status);
    }

    private static Map<String, String> parseOptions(String[] args) {
        Map<String, String> options = new LinkedHashMap<>();
        for (int i = 1; i < args.length; i++) {
            String arg = args[i];
            if (SWITCHES.contains(arg)) {
                options.put(arg, "true");
            } else if (arg.startsWith("--") && i + 1 < args.length) {
                options.put(arg, args[++i]);
            } else {
                throw new IllegalArgumentException("unexpected argument: " + arg);
            }
        }
        if (args.length > 0 && "--help".equals(args[0])) {
            options.put("--help", "true");
        }
        return options;
    }

    private static void usage(PrintStream stream) {
        stream.println("usage: java -cp zemberek-full.jar:. TurkishRuleLayer <command> [options]");
        stream.println("  postprocess [--in FILE] [--out FILE] [--no-morphology]");
        stream.println("  check       [--in FILE] [--no-morphology]          exit 1 when a rule fires");
        stream.println("  align       --in DATA --out DATA [--report JSON] [--format tsv|jsonl]");
        stream.println("              [--max-pair-cer 0.6] [--drop-misaligned] [--keep-duplicates]");
        stream.println("  evaluate    --in DATA [--model column|pipeline|input] [--postprocess]");
        stream.println("              [--report JSON] [--flags TSV] [--format tsv|jsonl]");
        stream.println("              [--raw-report JSON] (requires --postprocess)");
        stream.println("              [--max-category-cer 0] [--max-overall-cer 1] [--allow-violations]");
    }

    private static String readText(Map<String, String> options) throws IOException {
        String in = options.get("--in");
        byte[] bytes = in == null || "-".equals(in) ? System.in.readAllBytes() : Files.readAllBytes(Paths.get(in));
        return new String(bytes, StandardCharsets.UTF_8);
    }

    private static void writeText(Map<String, String> options, String text, PrintStream out) throws IOException {
        String path = options.get("--out");
        if (path == null || "-".equals(path)) {
            out.print(text);
        } else {
            Files.write(Paths.get(path), text.getBytes(StandardCharsets.UTF_8));
        }
    }

    private static Path requiredPath(Map<String, String> options, String name) {
        String value = options.get(name);
        if (value == null) {
            throw new IllegalArgumentException("missing " + name);
        }
        return Paths.get(value);
    }

    private static double doubleOption(Map<String, String> options, String name, double fallback) {
        String value = options.get(name);
        try {
            return value == null ? fallback : Double.parseDouble(value);
        } catch (NumberFormatException e) {
            throw new IllegalArgumentException(name + " expects a number: " + value);
        }
    }

    private static int runPostprocess(PostProcessor engine, Map<String, String> options, PrintStream out)
            throws IOException {
        writeText(options, engine.apply(readText(options)), out);
        return 0;
    }

    private static int runCheck(PostProcessor engine, Map<String, String> options, PrintStream out)
            throws IOException {
        List<Edit> violations = engine.violations(readText(options));
        for (Edit violation : violations) {
            out.println(violation.category().key + "\t" + escapeTsv(violation.before())
                    + "\t" + escapeTsv(violation.after()));
        }
        return violations.isEmpty() ? 0 : 1;
    }

    private static int runAlign(PostProcessor engine, TurkishMorphology morphology, Map<String, String> options,
                                PrintStream out, PrintStream err) throws IOException {
        Dataset dataset = Dataset.read(requiredPath(options, "--in"), options.get("--format"));
        DatasetAligner aligner = new DatasetAligner(engine, morphology,
                doubleOption(options, "--max-pair-cer", 0.6),
                options.containsKey("--drop-misaligned"), options.containsKey("--keep-duplicates"));
        DatasetAligner.Report report = aligner.align(dataset);
        dataset.write(requiredPath(options, "--out"));
        emitReport(options, report.toJson(), out);
        err.println("align: " + report.read + " read, " + report.written + " written, "
                + report.targetsChanged + " targets sanitized, " + report.flaggedMisaligned + " flagged");
        return 0;
    }

    private static int runEvaluate(PostProcessor engine, TurkishMorphology morphology, Map<String, String> options,
                                   PrintStream out, PrintStream err) throws Exception {
        Dataset dataset = Dataset.read(requiredPath(options, "--in"), options.get("--format"));
        if (dataset.inputKey == null || dataset.targetKey == null) {
            throw new IllegalArgumentException("dataset needs input and target columns");
        }
        String model = options.getOrDefault("--model", "column");
        Method pipeline = null;
        if ("pipeline".equals(model)) {
            pipeline = Class.forName("ZemberekSuggest").getMethod("correct", String.class);
        } else if ("column".equals(model) && dataset.predictionKey == null) {
            throw new IllegalArgumentException("--model column needs a prediction column " + PREDICTION_KEYS);
        } else if (!"column".equals(model) && !"input".equals(model)) {
            throw new IllegalArgumentException("--model must be column, pipeline or input");
        }
        boolean postprocess = options.containsKey("--postprocess");
        if (options.containsKey("--raw-report") && !postprocess) {
            throw new IllegalArgumentException("--raw-report requires --postprocess");
        }
        EvaluationGatekeeper gatekeeper = new EvaluationGatekeeper(engine, morphology,
                doubleOption(options, "--max-category-cer", 0.0),
                doubleOption(options, "--max-overall-cer", 1.0),
                options.containsKey("--allow-violations"));
        List<EvaluationGatekeeper.Row> rows = new ArrayList<>();
        for (Map<String, Object> record : dataset.rows) {
            String input = Dataset.text(record, dataset.inputKey);
            String target = Dataset.text(record, dataset.targetKey);
            String prediction;
            if (pipeline != null) {
                prediction = (String) pipeline.invoke(null, input);
            } else if ("input".equals(model)) {
                prediction = input;
            } else {
                prediction = Dataset.text(record, dataset.predictionKey);
            }
            prediction = prediction == null ? "" : prediction;
            rows.add(new EvaluationGatekeeper.Row(input, target, prediction));
        }
        EvaluationGatekeeper.Report report;
        if (postprocess) {
            EvaluationGatekeeper.ValidationResult validation;
            try {
                validation = gatekeeper.validateDecoded(rows);
            } catch (EvaluationGatekeeper.ValidationFailure failure) {
                validation = failure.result();
            }
            report = validation.corrected();
            if (options.containsKey("--raw-report")) {
                Files.writeString(Paths.get(options.get("--raw-report")),
                        validation.raw().toJson(), StandardCharsets.UTF_8);
            }
        } else {
            report = gatekeeper.evaluate(rows);
        }
        if (options.containsKey("--flags")) {
            StringBuilder flags = new StringBuilder("row\tkind\tcategory\ttarget\tprediction\n");
            for (EvaluationGatekeeper.Flag flag : report.flags()) {
                flags.append(flag.row()).append('\t').append(flag.kind()).append('\t')
                        .append(flag.category().key).append('\t').append(escapeTsv(flag.target()))
                        .append('\t').append(escapeTsv(flag.prediction())).append('\n');
            }
            Files.write(Paths.get(options.get("--flags")), flags.toString().getBytes(StandardCharsets.UTF_8));
        }
        emitReport(options, report.toJson(), out);
        err.println("evaluate: " + (report.passed() ? "PASS" : "FAIL " + report.failures())
                + " (rows=" + report.rows + ", overall_cer=" + formatRate(report.overallCer()) + ")");
        return report.passed() ? 0 : 1;
    }

    private static void emitReport(Map<String, String> options, String json, PrintStream out) throws IOException {
        String path = options.get("--report");
        if (path == null) {
            out.print(json);
        } else {
            Files.write(Paths.get(path), json.getBytes(StandardCharsets.UTF_8));
        }
    }
}
