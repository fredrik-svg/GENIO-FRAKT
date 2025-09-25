# Fraktberäkning Woo (GENIO-FRAKT) — utan Composer

Detta repo kräver **inte** Composer. GitHub Actions hämtar Plugin Update Checker (PUC) via `git clone` och lägger det i pluginmappen innan zip byggs.

Repo: https://github.com/fredrik-svg/GENIO-FRAKT/

## Flöde
1. Pusha till `main`.
2. Tagga en release, t.ex. `v1.3.2` – Actions hämtar PUC, bygger zip och lägger på Releases.
3. Ladda upp zip i WordPress. Framtida releaser dyker upp som uppdateringar i WP-admin.

## Versionering
- Höj `Version:` i pluginhuvudet och `FRAKTBERAKNING_WOO_VERSION`.
- Tagga: `git tag v1.3.2 && git push --tags`.
