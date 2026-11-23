# L3 — Narration Manager · Dream Job (livliv)

Troisième application Laravel du projet **Dream Job** : elle transforme un
texte de narration (offre d'emploi) en **vidéo 1080p prête à publier** —
voix, avatar lip-sync, habillage graphique, et **pack YouTube complet**
(titre, tags, description, transcripts, miniature).

Trois blocs existants sont réutilisés :

1. **MySQL** (base partagée `joboffers`) — les offres et les jobs de
   narration (table `narration_jobs`, alimentée par L2 via l'API machine).
2. **TTS locaux** — deux moteurs uniquement, appelés en CLI :
   - **Realistic-Air** (transformers, checkpoint local) pour le **français**,
     voix de référence **`francais1`** ;
   - **Habibi TTS MAR** (dialecte marocain) pour l'**arabe/darija**, voix de
     référence **`arab1`**.
   > Seuls `realisticair` et `habibi` existent dans l'application
   > (`config/tts.php`, `TtsManager`).
3. **Livliv Player** — le checkout `livliv-dev/player` existant, servi en
   lecture seule avec son **lip-sync natif audio-driven**.

**Résultat** (`status=completed` d'un job) : `storage/app/public` contient
l'audio WAV, la vidéo MP4 **1920×1080 (CRF 16)** et le pack YouTube —
miniature JPEG 1280×720, transcripts SRT/TXT, titre sans tashkeel avec
emojis + FOMO (≤ 90 caractères), description structurée (offre, détails,
lien, hashtags, CTA don **avec QR affiché dans la vidéo et le lien
whydonate dans la description**). L4 (uploadeur) ramasse ensuite tout ça.

---

## Requirements

| Composant | Exigence |
| --- | --- |
| PHP | 8.2 – 8.4 avec `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `curl` |
| Composer | 2.x (le dossier livré contient déjà `vendor/`) |
| MySQL | Serveur existant + base partagée `joboffers` |
| Node.js | Pour le rendu vidéo (`video-renderer/`, `npm install` une fois) |
| Chromium | Rendu headless des scènes (capturé par `video-renderer/render.mjs`) |
| ffmpeg / ffprobe | Binaires statiques installés par `npm install` de `video-renderer` |
| Realistic-Air | Environnement Python local (`realistic-air-env`) + checkpoint |
| Habibi TTS MAR | CLI local (`habibi-tts_infer-cli.exe`) |
| Ollama (11434) | Optionnel — titres/tags du pack YouTube via `qwen` local |

Tout tourne **en local, sur CPU** : aucun quota cloud, aucune clé d'API
payante. `demarrer-tout.bat` (racine du projet) démarre Apache/MySQL,
Ollama, les deux TTS détectés et tous les workers L1→L4 en un clic.

---

## Setup (résumé)

```bash
# 1. Dépendances PHP (le dossier livré contient déjà vendor/)
composer install          # optionnel si vendor/ est présent

# 2. Configuration
cp .env.example .env       # puis ajuster DB_*, REALISTICAIR_*, HABIBI_*,
php artisan key:generate    # LIVLIV_PLAYER_PATH, L3_STORAGE...

# 3. Migrations (narration_jobs, narration_validations, tables L3)
php artisan migrate

# 4. Rendu vidéo : une seule fois
cd video-renderer && npm install && cd ..

# 5. Vérification complète (base, TTS, rendu, ffmpeg, player)
php artisan narration:check
```

## Configuration TTS (`.env`)

| Variable | Rôle |
| --- | --- |
| `TTS_ENGINE_FR=realisticair` | moteur français (défaut) |
| `TTS_ENGINE_AR=habibi` | moteur arabe/darija (défaut) |
| `REALISTICAIR_PYTHON` | `…\realistic-air-env\Scripts\python.exe` |
| `REALISTICAIR_MODEL_DIR` | checkpoint Realistic-Air local |
| `REALISTICAIR_VOICE_FR=francais1` | **voix FR de production** |
| `HABIBI_CLI` | `…\habibi-env\Scripts\habibi-tts_infer-cli.exe` |
| `HABIBI_DIALECT=MAR` | dialecte marocain |
| `HABIBI_VOICE_AR=arab1` | **voix AR de production** |

Les voix de référence vivent dans le dossier partagé `voices/`
(`francais1.mp3/.txt`, `arab1.wav/.txt`, …). `php artisan narration:check`
vérifie chaque moteur (`health()`) et la présence des fichiers de voix.

---

## How it works

```
L2 (orchestrateur) ──POST /api/jobs──► file locale (job en attente)
                                          │
                            GenerateNarrationJob
                     ├─ TtsManager → RealisticAirClient (fr) / HabibiClient (ar)
                     │               (CLI locaux, chunks + ffmpeg, tempo 1.12)
                     ├─ RenderNarrationVideoJob → render.mjs (Chromium headless)
                     │    scène /render/{job} (signée) → 1080p CRF 16
                     │    + QR don en fin de vidéo (assets/qr-dream-job.png)
                     └─ GenerateYouTubePackJob → YouTubePack
                          titre sans tashkeel + emojis + FOMO (≤ 90),
                          tags, description (offre, détails, lien, hashtags,
                          CTA don whydonate en DERNIER bloc),
                          transcripts SRT/TXT horés, miniature 1280×720
                                          │
                            status=completed → L4 (l4:sync) ramasse le pack
```

- Le **titre publié ne porte jamais de tashkeel** (harakat retirés à la
  source : L2 vocalise uniquement pour la voix de narration).
- La **description** se termine TOUJOURS par le bloc don ; L4 insère le lien
  croisé FR↔AR et les réseaux sociaux juste avant ce bloc.
- Le **QR du don** est affiché en fin de vidéo (render) et le lien
  `whydonate` figure dans la description et le commentaire auteur (L4).

## Routes principales

| Route | Rôle |
| --- | --- |
| `GET /` | interface (sélection texte/avatar, génération, validation) |
| `GET /api/narrations/{key}` | une ligne de narration (lecture seule) |
| `GET /api/tts/status` · `/api/tts/voices` | santé des moteurs TTS / voix |
| `POST /api/generate` | synthèse + stockage WAV (moteur selon langue) |
| `POST /api/validate` · `/api/reset` | validation / reset des brouillons |
| `POST /api/video/{id}` · `/api/theme/{id}` | job vidéo depuis une validation / thème |
| `POST /api/youtube/{id}` | (re)génération du pack YouTube |
| `GET/POST /api/jobs` (middleware `narration.api`) | API machine pour L2 |
| `GET /render/{job}` (signée, stateless) | scène du rendu headless |
| `GET /render/thumbnail/{job}` | scène miniature 1280×720 |
| `GET /livliv/dist/*` · `/livliv/characters/*` | player + avatars, lecture seule |
| `GET /media/audio|video|thumbnail|transcript/*` | fichiers générés |

## Dépannage

| Symptôme | Solution |
| --- | --- |
| Chip « TTS: down » | `php artisan narration:check` : il indique quel moteur (realisticair/habibi) et quel chemin est fautif |
| « TTS engine "…" is not installed » | id inconnu : moteurs = `realisticair` et `habibi` uniquement (anciens moteurs retirés) |
| Generation times out | `REALISTICAIR_TIMEOUT` / `HABIBI_TIMEOUT` (défaut 14400 s : la synthèse CPU n'est pas temps réel) |
| Rendu vidéo vide | vérifier `npm install` dans `video-renderer` et la présence de Chromium |
| `dist/ build missing` | `cd livliv-dev/player && npm ci && npm run build` (une fois) |

## Notes & scope

- CPU only — aucun service cloud, aucune API payante.
- **Deux moteurs TTS seulement** (Realistic-Air `francais1` FR, Habibi MAR
  `arab1` AR) ; les anciens moteurs ont été retirés du code,
  de la configuration et des routes.
- Le player Livliv, ses personnages et son rendu ne sont jamais modifiés.
- L4 (uploadeur YouTube + réseaux sociaux) est une application séparée :
  voir `laravel-4-youtube-uploader/README.md`.
