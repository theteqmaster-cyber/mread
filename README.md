# Cannai • mRead (Web & Gateway Study Engine)

Calm, course-grounded AI study studio and StudyVault indexer running inside **Mphatic Gateway** — turning local NoTak notes and Ulwazi lecture PDFs into structured JSON knowledge packs for instant Groq-powered tutoring, 5-question quizzes, and native Android sync.

## Architecture
- **Python Study Indexer (`indexer.py`)** — Extracts text, builds chunked per-course JSON catalogs, and keeps local caches synced with iLearn Bridge.
- **Grounded Chat, Quiz & Diagram Bridge (`api.php`, `bridge_manifest.php`, `pic_get.php`, `pic_serve.php`)** — Serves course chunks, visual diagrams, and streaming AI sessions with citation alignment.
- **Mobile LAN Companion API (`mobile_api.php`, `sync.php`, `download_apk.php`)** — Powers delta course-pack sync and QR pairing for [mread-flutter](https://github.com/theteqmaster-cyber/mread-flutter) with outside-webroot env authentication.
- **Local Persistence (`db.php`)** — Lightweight SQLite storage for sessions, transcripts, and paired devices (gitignored under `data/`).

---

*Built by **Mphathisi Ndlovu** (`Teqmaster` / `Mphatic`) under **M.P.A.S** · [mphathisi.com](https://mphathisi.com) · [iDevMight29K](https://idevmight29k.vercel.app) · [@theteqmaster-cyber](https://github.com/theteqmaster-cyber)*
