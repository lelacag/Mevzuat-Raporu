import java.io.IOException;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.List;
import java.util.concurrent.atomic.AtomicInteger;

/** Executable lifecycle contract tests; no model, database or training run is required. */
public final class TurkishRuleLayerIntegrationTest {
    private static int assertions;

    private TurkishRuleLayerIntegrationTest() {
    }

    public static void main(String[] args) throws IOException {
        var morphology = TurkishRuleLayer.defaultMorphology();
        var engine = new TurkishRuleLayer.PostProcessor(morphology);
        var aligner = new TurkishRuleLayer.DatasetAligner(engine, morphology, 0.6, true, false);
        var gate = new TurkishRuleLayer.EvaluationGatekeeper(engine, morphology, 0, 0, false);

        var rawPairs = List.of(
                new TurkishRuleLayer.DatasetAligner.Pair(
                        "\uFEFFKimse bilgi vermediler.\u00A0", "Kimse bilgi vermediler ."),
                new TurkishRuleLayer.DatasetAligner.Pair(
                        "Kimse bilgi vermediler.", "Kimse bilgi vermedi."),
                new TurkishRuleLayer.DatasetAligner.Pair(" ", "Bir hedef."),
                new TurkishRuleLayer.DatasetAligner.Pair(
                        "Yarın sabah erkenden yola çıkacağız.", "Toplantı ertelendi."),
                new TurkishRuleLayer.DatasetAligner.Pair(
                        "sonrada gideriz. şu an", "sonrada gideriz. şu an"));
        AtomicInteger tokenizations = new AtomicInteger();
        // A tokenizer spy observes exactly what the real model encoder would receive.
        var prepared = aligner.prepareTraining(rawPairs, (input, target) -> {
            tokenizations.incrementAndGet();
            check(engine.violations(target).isEmpty(), "tokenizer must never see an uncorrected label");
            return new TurkishRuleLayer.DatasetAligner.Pair(input, target);
        });
        check(tokenizations.get() == 2, "dropped rows must not reach tokenization");
        check(prepared.pairs().equals(prepared.examples()), "inputs and labels must remain paired");
        check(prepared.pairs().get(0).input().equals("Kimse bilgi vermediler."),
                "source errors must survive sanitization");
        check(prepared.pairs().get(0).target().equals("Kimse bilgi vermedi."),
                "target agreement must be corrected before encoding");
        check(prepared.pairs().get(1).target().equals("Sonra da gideriz. Şu an"),
                "clitic and sentence casing must be corrected before encoding");
        check(rawPairs.get(0).input().startsWith("\uFEFF"), "caller-owned pairs must not be mutated");
        check(prepared.alignment().toJson().contains("\"dropped_duplicates\": 1"), "duplicate report");
        check(prepared.alignment().toJson().contains("\"dropped_empty\": 1"), "empty-row report");
        check(prepared.alignment().toJson().contains("\"dropped_misaligned\": 1"), "misalignment report");
        expect(UnsupportedOperationException.class, () -> prepared.examples().clear());

        var reviewOnly = new TurkishRuleLayer.DatasetAligner(engine, morphology, 0.6, false, false);
        AtomicInteger rejectedTokenizations = new AtomicInteger();
        expect(IllegalArgumentException.class, () -> reviewOnly.prepareTraining(rawPairs, (input, target) -> {
            rejectedTokenizations.incrementAndGet();
            return input;
        }));
        check(rejectedTokenizations.get() == 0, "unresolved alignment flags must block all tokenization");
        expect(IllegalArgumentException.class, () -> aligner.prepareTraining(
                List.of(new TurkishRuleLayer.DatasetAligner.Pair("", "")), (input, target) -> input));
        expect(IllegalArgumentException.class, () -> aligner.prepareTraining(
                List.of(new TurkishRuleLayer.DatasetAligner.Pair("Bitti.", "Bitti.")),
                (input, target) -> null));
        var tokenizerFailure = new IllegalStateException("encoder failed");
        try {
            aligner.prepareTraining(
                    List.of(new TurkishRuleLayer.DatasetAligner.Pair("Bitti.", "Bitti.")),
                    (input, target) -> { throw tokenizerFailure; });
            throw new AssertionError("encoder errors must propagate");
        } catch (IllegalStateException failure) {
            check(failure == tokenizerFailure, "encoder failure must not be replaced or swallowed");
        }
        testFilePreparation(aligner);

        var decoded = List.of(
                new TurkishRuleLayer.EvaluationGatekeeper.Row(
                        "Herkes vermediler.", "Herkes vermedi.", "Herkes vermediler."),
                new TurkishRuleLayer.EvaluationGatekeeper.Row(
                        "Sonrada geldik.", "Sonra da geldik.", "Sonrada geldik."),
                new TurkishRuleLayer.EvaluationGatekeeper.Row(
                        "Herkes; geldi.", "Herkes, geldi.", "Herkes; geldi."),
                new TurkishRuleLayer.EvaluationGatekeeper.Row(
                        "Bitti. şu an.", "Bitti. Şu an.", "Bitti. şu an."));
        var validation = gate.validateDecoded(decoded);
        check(!validation.raw().passed(), "repairs must not hide the raw model's failures");
        check(validation.corrected().passed(), "corrected validation output must pass");
        check(validation.corrected().overallCer() == 0, "delivered output CER must be exact");
        check(validation.correctedRows().stream().allMatch(row -> row.target().equals(row.prediction())),
                "the reported corrected outputs must match the gold labels");
        check(decoded.get(0).prediction().equals("Herkes vermediler."), "raw outputs must not be mutated");
        verifyCategory(validation, TurkishRuleLayer.Category.SUBJECT_VERB_AGREEMENT, 3, 7);
        verifyCategory(validation, TurkishRuleLayer.Category.CLITIC_SPACING, 1, 8);
        verifyCategory(validation, TurkishRuleLayer.Category.CONTEXTUAL_PUNCTUATION, 1, 1);
        verifyCategory(validation, TurkishRuleLayer.Category.SENTENCE_CAPITALIZATION, 1, 2);

        var incorrectMeaning = List.of(new TurkishRuleLayer.EvaluationGatekeeper.Row(
                "Bitti.", "Bitti.", "Geldi."));
        try {
            gate.validateDecoded(incorrectMeaning);
            throw new AssertionError("failed validation must stop checkpoint promotion");
        } catch (TurkishRuleLayer.EvaluationGatekeeper.ValidationFailure failure) {
            check(!failure.result().raw().passed(), "raw report must survive a rejected validation");
            check(!failure.result().corrected().passed(), "corrected report must explain rejection");
            check(!failure.result().corrected().failures().isEmpty(), "rejection must include reasons");
        }
        var noisyGold = List.of(new TurkishRuleLayer.EvaluationGatekeeper.Row(
                "Sonrada geldik.", "Sonrada geldik.", "Sonrada geldik."));
        check(!gate.evaluate(noisyGold).passed(), "identical dirty target and prediction must not pass");
        check(gate.evaluate(noisyGold).flags().stream().anyMatch(flag -> flag.kind().equals("target_violation")),
                "invalid gold labels must be flagged explicitly");
        expect(TurkishRuleLayer.EvaluationGatekeeper.ValidationFailure.class,
                () -> gate.validateDecoded(noisyGold));
        check(!gate.evaluate(List.of()).passed(), "an empty validation split must fail");
        check(!gate.evaluate(List.of(new TurkishRuleLayer.EvaluationGatekeeper.Row(
                "Bitti.", "", "Bitti."))).passed(), "empty gold must fail");
        check(!gate.evaluate(List.of(new TurkishRuleLayer.EvaluationGatekeeper.Row(
                "Bitti.", "Bitti.", null))).passed(), "missing prediction must fail");
        var permissiveGate = new TurkishRuleLayer.EvaluationGatekeeper(engine, morphology, 1, 10, true);
        check(!permissiveGate.evaluate(List.of(new TurkishRuleLayer.EvaluationGatekeeper.Row(
                "Bitti.", "Bitti.", " "))).passed(), "permissive thresholds cannot allow blank predictions");
        check(!permissiveGate.evaluate(List.of(new TurkishRuleLayer.EvaluationGatekeeper.Row(
                null, "Bitti.", "Bitti."))).passed(), "missing input must fail even with exact predictions");
        check(!permissiveGate.evaluate(noisyGold).passed(), "allowViolations must not allow invalid gold");

        for (double invalid : new double[] {Double.NaN, Double.POSITIVE_INFINITY, Double.NEGATIVE_INFINITY, -1}) {
            expect(IllegalArgumentException.class,
                    () -> new TurkishRuleLayer.EvaluationGatekeeper(engine, morphology, invalid, 0, false));
            expect(IllegalArgumentException.class,
                    () -> new TurkishRuleLayer.EvaluationGatekeeper(engine, morphology, 0, invalid, false));
            expect(IllegalArgumentException.class,
                    () -> new TurkishRuleLayer.DatasetAligner(engine, morphology, invalid, true, false));
        }
        check(TurkishRuleLayer.charDistance("a😀b", "ab") == 1, "CER counts code points, not UTF-16 units");
        check(Math.abs(TurkishRuleLayer.cer("a😀b", "ab") - 1.0 / 3) < 1e-12, "Unicode CER denominator");
        check(TurkishRuleLayer.charDistance("şu", "Şu") == 1, "Turkish case counts as one edit");
        check(TurkishRuleLayer.charDistance("", "😀") == 1, "Unicode insertion distance");
        check(gate.evaluate(List.of(new TurkishRuleLayer.EvaluationGatekeeper.Row(
                "Bitti. 😀", "Bitti. 😀", "Bitti."))).overallCer() == 0.25, "corpus CER uses code points");
        System.out.println(assertions + " lifecycle integration assertions passed.");
    }

    private static void testFilePreparation(TurkishRuleLayer.DatasetAligner aligner) throws IOException {
        Path directory = Files.createTempDirectory("turkish-rule-lifecycle-");
        Path tsv = directory.resolve("train.tsv");
        Path jsonl = directory.resolve("train.jsonl");
        try {
            Files.writeString(tsv, "input\ttarget\nHerkes; geldi.\tHerkes; geldi.\n", StandardCharsets.UTF_8);
            Files.writeString(jsonl,
                    "{\"input\":\"Herkes; geldi.\",\"target\":\"Herkes; geldi.\",\"id\":7}\n",
                    StandardCharsets.UTF_8);
            for (Path path : List.of(tsv, jsonl)) {
                var prepared = aligner.prepareTraining(path, null, (input, target) -> List.of(input, target));
                check(prepared.examples().equals(List.of(List.of("Herkes; geldi.", "Herkes, geldi."))),
                        "file loader must align before its tokenizer callback: " + path.getFileName());
            }
            try {
                aligner.prepareTraining(tsv, "xml", (input, target) -> input);
                throw new AssertionError("unsupported data formats must fail");
            } catch (IllegalArgumentException expected) {
                assertions++;
            }
        } finally {
            Files.deleteIfExists(tsv);
            Files.deleteIfExists(jsonl);
            Files.delete(directory);
        }
    }

    private static void verifyCategory(
            TurkishRuleLayer.EvaluationGatekeeper.ValidationResult result,
            TurkishRuleLayer.Category category, long errors, long characters) {
        var stats = result.raw().stats(category);
        check(stats.characterErrors() == errors, category.key + " character errors");
        check(stats.targetCharacters() == characters, category.key + " target character count");
        check(Math.abs(stats.cer() - (double) errors / characters) < 1e-12, category.key + " exact CER");
        check(stats.residualViolations() > 0, category.key + " raw rule violations");
        check(result.corrected().stats(category).cer() == 0, category.key + " postprocessed CER");
    }

    private static void expect(Class<? extends RuntimeException> type, Runnable action) {
        try {
            action.run();
            throw new AssertionError("Expected " + type.getSimpleName());
        } catch (RuntimeException failure) {
            check(type.isInstance(failure), "expected " + type.getSimpleName() + ", got " + failure);
        }
    }

    private static void check(boolean condition, String message) {
        if (!condition) {
            throw new AssertionError(message);
        }
        assertions++;
    }
}
