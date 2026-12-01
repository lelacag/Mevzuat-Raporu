# Zemberek normalization data (optional)

The demo already corrects leetspeak, spelling, clitics, and question particles without these files.

To enable Zemberek's full `TurkishSentenceNormalizer` + 2-gram LM (noisy informal Turkish ranking), install:

```
zemberek-data/
  normalization/
    lookup-from-graph
    ascii-map
    split
  lm/
    lm.2gram.slm
```

Official package (≈100 MB):  
https://drive.google.com/drive/folders/1tztjRiUs9BOTH-tb1v7FWyixl-iUpydW

Or set `ZEMBEREK_DATA_ROOT` to a directory containing the same layout.

If files are missing, the Java helper skips the sentence normalizer and continues with the local pipeline (no crash).

Note: loading the LM on every PHP request starts a fresh JVM and may add latency; measure before relying on it in production.
