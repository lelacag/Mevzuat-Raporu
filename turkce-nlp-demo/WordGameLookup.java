import java.util.Locale;
import zemberek.core.turkish.SecondaryPos;
import zemberek.morphology.TurkishMorphology;

class WordGameLookup {
    public static void main(String[] args) {
        if (args.length != 1 || !args[0].matches("[ABCÇDEFGĞHIİJKLMNOÖPRSŞTUÜVYZ]{5}")) {
            throw new IllegalArgumentException("Expected one normalized five-letter Turkish word");
        }
        String word = args[0].toLowerCase(Locale.forLanguageTag("tr"));
        boolean accepted = TurkishMorphology.createWithDefaults().analyze(word).stream()
                .anyMatch(analysis -> !analysis.isUnknown() && !analysis.isRuntime()
                        && analysis.getDictionaryItem().secondaryPos != SecondaryPos.ProperNoun
                        && analysis.getDictionaryItem().secondaryPos != SecondaryPos.Abbreviation
                        && analysis.getDictionaryItem().secondaryPos != SecondaryPos.RegularAbbreviation);
        System.out.println(accepted ? "WORD_GAME_ACCEPTED" : "WORD_GAME_REJECTED");
    }
}
