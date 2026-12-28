#!/usr/bin/env python3
"""
indexer.py — Builds clean, sanitized, per-course JSON knowledge bases from iLearn Bridge
(NoTak StudyVault + Zwanane DB & Library) for Cannai • mRead.
"""

import argparse
import datetime as dt
import fcntl
import html
import json
import os
import re
import subprocess
import unicodedata
import xml.etree.ElementTree as ET
import zipfile
from collections import Counter, defaultdict
from html.parser import HTMLParser
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

MREAD_DIR = Path("/var/www/html/mread")
DATA_DIR = MREAD_DIR / "data"
COURSES_DIR = DATA_DIR / "courses"
TRANSCRIPTS_DIR = DATA_DIR / "transcripts"
CATALOG_FILE = DATA_DIR / "catalog.json"
LOCK_FILE = DATA_DIR / "indexer.lock"
MANIFEST_PHP = MREAD_DIR / "bridge_manifest.php"

EXAM_INTEL_RULES = [
    ("lecturer_tips", re.compile(r"\b(urgent|exam\s*tips?|exam\s*structure|must\s*know|take\s*note|take\s*action|last\s*words|tips)\b", re.I)),
    ("past_test", re.compile(r"\b(in[\s_-]*class|test\s*1|test1|test\s*2|test2)\b", re.I)),
    ("question_bank", re.compile(r"\b(care\s*package|question\s*bank|practice\s*questions?)\b", re.I)),
    ("past_exam", re.compile(r"\b(special\s*exam|main\s*exam|question\s*paper|exam\s*answers?|\b202[3-6]\s*exam\b)\b", re.I)),
    ("course_outline", re.compile(r"\b(course\s*outline|courseoutline|syllabus)\b", re.I)),
    ("assignment", re.compile(r"\b(practical\s*assignment|theory\s*assignment|assignment)\b", re.I)),
]

COURSE_FOCAL_DIRECTIVES: Dict[str, List[str]] = {
    "scs_2210": [
        "SCS 2210 Course Outline (Lecturer: W. Mapenduka, G41 Lab Mon AM & Tue PM — Revised 2025): 8 modules across 12 weeks: (1) Intro to Mobile Platforms & Frameworks, (2) Principles of Mobile App Design & Dev (Architecture, Material/HIG, Methodologies, 6-Stage Lifecycle, Memory Management), (3) Platform & Dev Framework (Android Studio, 4 Android Components, Flutter Architecture/Skia, DevTools/Supernova/Panache), (4) Dart Programming (types, operators ~/ and ??=, loops, functions/recursion, OOP/constructors), (5) UI Design & Graphics (Widgets, Layouts, Gestures, Ephemeral vs App State, Orientation, Animation, Navigation), (6) Data Storage & Persistence (DBs, Files, User Preferences), (7) Packages/Testing/Deployment, (8) Services (Networking, Maps/GPS, Privacy/Ethics, Mobile Security, Mobile & Cloud). Continuous Assessment = 40%: Theory Assignment 10% (Due 17 Dec 2026), Practical Assignment 10% (Due 22 Jan 2027), Group Mini-Project 5% (TBA), Test 15% (TBA).",
        "URGENT Theory Assignment (70 Marks, Due 17 Dec 2026 — cite only used references; checked for AI plagiarism): Q1a [15] Analyse how Flutter's widget-based architecture & rendering engine (Skia/Impeller) achieve cross-platform UI/UX consistency, plus advantages & limitations; Q1b [15] Evaluate factors for choosing a mobile framework for heavy hardware access (camera, sensors, Bluetooth) and justify a recommendation; Q2 [20] Evaluate how virtualization, AI, and hardware acceleration shape performance, security, functionality, and future mobile computing; Q3 [20] Analyse how global design guidelines (Material Design, Apple HIG) evolve for foldables, wearables, and AR/VR.",
        "Practical Assignment (50 Marks, Due 22 Jan 2027 — submit compressed project folder; creativity & UI/UX graded): Build Flutter project `smart_health_app` (SmartHealth medical aid prototype) with: (1) Register & Login, (2) View personal medical info, (3) Track monthly claims, (4) Submit a new claim with supporting documents, (5) Receive notifications on claim status updates.",
        "Lecture 1–8 + Class Wrap-Up Directives: Master modular Flutter folder structure (reusable button/widget components, models/DB, Riverpod/BLoC state management, consistent state-managed App Theme, Git commit/merge), Android Material Design (FAB, AppBar, Drawer, Z-elevation shadows, Material You) vs Apple HIG (Clarity, Deference, Depth + Consistency, Feedback, Metaphors, Direct Manipulation, User Control), Android 4 components (Activities, Services, Content Providers, Broadcast Receivers), Memory Management (ART/Dalvik paging & GC vs iOS ARC), GestureDetector Pan-vs-Drag crash trap, Ephemeral vs App state, and Navigation (Navigator.push/pop, Named Routes, passing constructor data, showModalBottomSheet, PageRouteBuilder).",
        "Group Mini-Project (5% — Campus App Case Study): Build a functional campus app following UX guidelines targeting at least 30 real users (20 outside class + 10 in class), covering campus navigation (with 3D), campus health, skill share, campus library (books & past papers), campus events, campus news, and finance hub (banks/EcoCash/Mastercard).",
    ],
    "scs_2203": [
        "SCS 2203 Active Course Directive (G41 Lab Mon PM & Tue AM — Lecture 2 Online, 8 Dec 2026, Lecturer Tsitsi Ze...): Bayes' Theorem is a core, unavoidable exam pillar ('you cannot run away from Bayes' theorem — watch YouTube and practice before January lectures resume').",
        "Confirmed Lecture 2 Worked Bayes' Theorem Example (Pleas & Prison Sentences — Miro Whiteboard): P(P)=0.45, P(NP)=0.55, P(G|P)=0.40, P(NG|P)=0.60, P(G|NP)=0.55, P(NG|NP)=0.45 => P(NP)=0.55; Law of Total Probability P(G) = 0.45(0.40) + 0.55(0.55) = 0.18 + 0.3025 = 0.4825; Bayes' Theorem P(NP|G) = 0.3025 / 0.4825 = 121/193 ≈ 0.6269 (62.69%). Always verify tree branch probabilities sum to 1 and distinguish P(A|B) from P(B|A).",
        "Also logged in LTrack (Part 2 Lab, Mr. Chilumani): Patent design / physical implementation / side & bottom views / SADDM design. Note: SCS 2203 course outline and Bayes' theorem PDF have not yet been uploaded to Ulwazi.",
    ],
    "scs_2209": [
        "SCS 2209 Computational Modelling (Active Course — G41 Lab Wed AM & Thu AM): Currently contains the Zimknows road-safety & peer-to-peer mesh ('Data Caterpillar') project plan note in Notak. Upload the SCS 2209 course outline and lecture slides to Ulwazi when available so mRead AI can index formal modelling topics.",
    ],
    "scs_2211": [
        "Mr. Bhuru Exam Alert (Quality Case — HIMS 6-month 3-hospital project): Master Cost of Quality (CoQ), Cost of Opportunity, Prevention/Appraisal/Internal Failure/External Failure with concrete system examples, why defect count alone fails, 3 development quality metrics, and impact of 42% unit test coverage on reliability & maintainability.",
        "Mr. Bhuru Exam Alert (Testing & Release Management): Contrast QA vs QC across SDLC; rebut 'testing is only QA's job' (dev/tester/PM roles); know Unit/Integration/System/Acceptance testing, Risk-Based Testing & 4-step Testing Prioritisation (identify → likelihood/impact → rank → allocate); 4 failure consequences (operational, financial, legal, reputational); Go/No-Go vs Conditional Release; 5 measurable release/exit criteria; and Software Quality Audits + continuous improvement.",
        "Mr. Bhuru Exam Alert (100-Mark EVM Paper — NEDMS & 5 EAC Forecasting Cases): Master PV, EV, AC, BAC, SV, CV, SPI, CPI, % Complete (EV/BAC — refute the '60% spent = 60% done' spend fallacy!), Revised Duration (Planned/SPI), SV vs SPI, CV vs CPI, graphical EVM reporting benefits, PMB purpose, 3 EVM limitations in software, Brooks's Law, and ALL 4 EAC formulas (Typical BAC/CPI, Atypical AC+(BAC-EV), Combined AC+(BAC-EV)/(CPI*SPI), Bottom-Up AC+New ETC) plus explaining WHY each gives a different forecast and which assumption fits the scenario.",
        "Always accompany every numerical EVM/CBA/PERT calculation with clear PM interpretation ('what does this mean for you as a Project Manager and what corrective actions should you take?').",
    ],
    "scs_2212": [
        "Mr. K. G. Mahute Exam Directives: The whole exam comes directly from the SCS 2212 Course Module, exercises, Test 1, In-Class Test 2, PowerPoints, and class lectures. Balanced paper: theory + math/calculation/programming — mastering BOTH earns a Distinction.",
        "Mr. Mahute Mark-Depth Rule: Be strictly guided by marks — never write short responses for 10+ marks (provide 5–10 well-explained points with worked examples/pseudocode). Analyze hard sentences carefully and never leave blanks.",
        "Confirmed Test 1 & In-Class Test 2 Patterns (Mr. Mguni): (1) Formal Big-O / Big-Omega / Big-Theta proofs with explicit constants c, c1, c2, k (e.g., 3n² log n + 5n + 10, 5n + 20) and why Θ tells more than O alone; (2) Selection Sort & Insertion Sort pseudocode + input/output + best/worst working + nearly-sorted recommendations; (3) Strassen's 2×2 M1..M7 & C11..C22 calculations + Master Theorem solving 7T(n/2)+Θ(n²) vs 8T(n/2)+Θ(n²) + 8×8 multiplication counts (343 vs 512); (4) Dijkstra's step-by-step distance table (ZETDC depots) + route sequence + negative-edge failure; (5) Recursion tree & Top-Down Memoization trace for Fibonacci (Fib(5)=15 calls, Fib(6) memo table, O(2^n) → O(n)).",
        "Also cover key Course Module sections: 6 characteristics of algorithms, Space complexity S(P)=c+Sp, Amortized Analysis, Greedy (Fractional Knapsack, Job Sequencing, Optimal Merge), Dynamic Programming (0-1 Knapsack, LCS, Multistage Graph, OBST, TSP), BFS/DFS, Prim/Kruskal, Bellman-Ford, Binary Heaps, Quick/Merge/Heap/Radix Sort, Backtracking (N-Queens/Subset Sum), P/NP/NP-Hard/NP-Complete, Cook's Theorem, Max Clique, Vertex Cover, and Hill Climbing.",
    ],
    "scs_2214": [
        "SCS 2214 Group Project Exam Format (Main: Section A Q1–Q2 compulsory = 40 marks, Section B choose 3 of Q3–Q6 = 60 marks; Special: choose 4 of 5 × 25 marks). Always anchor every answer directly in Group 6 (SHOPPING)'s Arduino-Based Autonomous Delivery Robot (Egrocca / ShopDroid), $70 single hardware kit, 5-week 10-member project (WP1–WP10), and Mphathisi Ndlovu's Programmer 2 role (keypad input, 6-digit OTP validation verifyOtp, LOCK_PIN=4 lock-control logic, and HTML/CSS/JS Egrocca operator dashboard prototype).",
        "Strict Honesty Boundary (Updated 2023–2025 Model Answer Scripts): Implemented on physical Arduino Uno hardware = L298N motor control (Ch A 5,8,9; Ch B 6,10,11; fwd 160; right 150/450ms), HC-SR04 obstacle avoidance (TRIG 12, ECHO 13, 25 cm threshold, OA-01..07 passed), keypad OTP validation (UT-07..09). Prototyped/Simulated = Egrocca browser dashboard (sample data), Python secrets/HMAC-SHA256 OTP reference (10-min expiry), ROS 2/Gazebo/Node-RED/XOD (Upper CASE tools, NOT Arduino runtime). Proposed/Future = physical lock actuator & driver, live GSM/USSD gateway, 7-entity backend DB, wheel encoders/localisation, outdoor rural trials.",
        "Core Recurring Exam Pillars: 10 specialist roles (Reuben Mugwamba PM, Melissa Dube SE, Siyabonga Khumalo SysEng, Daphne Ncube NetEng, Lisa Tshenamo Prog 1, Mphathisi Ndlovu Prog 2, Hopewell Z Ndlovu Tester 41 tests, Madyauta Isaac DBA 7 entities, Vongai Mukwakwami AI/ML, Prince Mubayi CSO), 5 group processes, Design Science Research (Hevner 2004) + Iterative SDLC, 5 UML diagrams + Context/Flowchart + technical decisions guided, GUI wireframes + Appendix L commented C++ code, Feasibility Defense (Technical/Economic/Operational/Schedule), Business Case (6 options) & Egrocca Business Model Canvas, IP Law (Patent vs Copyright, Trademark), and 8 AI/ML ethical challenges.",
    ],
}

TEXT_EXTENSIONS = {
    "md", "markdown", "txt", "csv", "tsv", "json", "sql", "py", "php",
    "js", "ts", "jsx", "tsx", "css", "yaml", "yml", "xml", "log", "ini", "sh"
}

STOPWORDS = {
    "the", "and", "for", "that", "this", "with", "from", "are", "was", "were",
    "have", "has", "had", "not", "but", "what", "when", "where", "which", "who",
    "how", "why", "can", "will", "would", "could", "should", "into", "about",
    "also", "been", "being", "their", "there", "these", "those", "them", "they",
    "your", "you", "our", "out", "all", "any", "each", "more", "most", "other",
    "such", "only", "than", "then", "use", "used", "using", "one", "two", "may",
    "its", "it", "between", "through", "over", "under", "within", "chapter",
    "section", "page", "slide", "lecture", "notes", "course", "figure", "table",
    "http", "https", "www", "com", "org", "pdf", "docx", "pptx", "file", "data"
}


class _HTMLTextExtractor(HTMLParser):
    def __init__(self) -> None:
        super().__init__()
        self._skip_depth = 0
        self._parts: List[str] = []

    def handle_starttag(self, tag: str, attrs: List[Tuple[str, Optional[str]]]) -> None:
        t = tag.lower()
        if t in {"script", "style", "noscript", "svg"}:
            self._skip_depth += 1
        elif t in {"p", "div", "br", "li", "h1", "h2", "h3", "h4", "h5", "tr", "section"}:
            self._parts.append("\n")

    def handle_endtag(self, tag: str) -> None:
        t = tag.lower()
        if t in {"script", "style", "noscript", "svg"} and self._skip_depth > 0:
            self._skip_depth -= 1
        elif t in {"p", "div", "li", "h1", "h2", "h3", "h4", "h5", "tr"}:
            self._parts.append("\n")

    def handle_data(self, data: str) -> None:
        if self._skip_depth == 0 and data:
            self._parts.append(data)

    def get_text(self) -> str:
        return "".join(self._parts)


def slugify_course(name: str) -> str:
    clean = unicodedata.normalize("NFKD", name or "General").encode("ascii", "ignore").decode("ascii")
    slug = re.sub(r"[^a-zA-Z0-9]+", "_", clean.strip().lower()).strip("_")
    return slug or "general"


def sanitize_text(raw: str, max_chars: int = 180000) -> str:
    if not raw:
        return ""
    text = unicodedata.normalize("NFKC", raw)
    # Strip control characters except tab and newline
    text = re.sub(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x9f]", " ", text)
    text = text.replace("\r\n", "\n").replace("\r", "\n")
    # Collapse horizontal runs of spaces and noisy punctuation fences
    cleaned_lines: List[str] = []
    for line in text.split("\n"):
        line = re.sub(r"[ \t]+", " ", line).strip()
        if not line:
            cleaned_lines.append("")
            continue
        # Drop single-character page-number junk lines or repeated separator bars
        if re.fullmatch(r"[-_=*~.]{5,}", line):
            continue
        cleaned_lines.append(line)
    text = "\n".join(cleaned_lines)
    text = re.sub(r"\n{3,}", "\n\n", text).strip()
    if len(text) > max_chars:
        text = text[:max_chars].rsplit(" ", 1)[0]
    return text


def extract_keywords(text: str, title: str = "", limit: int = 12) -> List[str]:
    tokens = re.findall(r"[a-zA-Z][a-zA-Z0-9_-]{2,28}", f"{title} {title} {text[:24000]}".lower())
    counts: Counter = Counter()
    for tok in tokens:
        if tok in STOPWORDS or tok.isdigit():
            continue
        counts[tok] += 1
    return [w for w, _ in counts.most_common(limit)]


def chunk_text(text: str, doc_id: str, doc_title: str, course: str, source: str, target_chars: int = 1400, overlap: int = 180) -> List[Dict[str, Any]]:
    if not text:
        return []
    paragraphs = [p.strip() for p in re.split(r"\n{2,}", text) if p.strip()]
    chunks: List[Dict[str, Any]] = []
    buf = ""

    def push_chunk(body: str) -> None:
        b = body.strip()
        if len(b) < 25:
            return
        idx = len(chunks)
        chunks.append({
            "chunk_id": f"{doc_id}#{idx}",
            "doc_id": doc_id,
            "doc_title": doc_title,
            "course": course,
            "source": source,
            "section_index": idx,
            "word_count": len(b.split()),
            "text": b,
        })

    for para in paragraphs:
        # Handle single huge paragraph cleanly
        if len(para) > target_chars * 1.35:
            if buf:
                push_chunk(buf)
                buf = ""
            start = 0
            while start < len(para):
                end = min(len(para), start + target_chars)
                if end < len(para):
                    space_pos = para.rfind(" ", start + int(target_chars * 0.6), end)
                    if space_pos > start:
                        end = space_pos
                push_chunk(para[start:end])
                if end >= len(para):
                    break
                start = max(start + 100, end - overlap)
            continue

        if len(buf) + len(para) + 2 <= target_chars:
            buf = f"{buf}\n\n{para}".strip() if buf else para
        else:
            push_chunk(buf)
            tail = buf[-overlap:] if overlap > 0 and len(buf) > overlap else ""
            if tail and " " in tail:
                tail = tail.split(" ", 1)[1]
            buf = f"{tail}\n\n{para}".strip() if tail else para

    if buf:
        push_chunk(buf)
    return chunks


def extract_pdf_text(path: str) -> str:
    try:
        res = subprocess.run(
            ["/usr/bin/pdftotext", "-nopgbrk", "-enc", "UTF-8", path, "-"],
            capture_output=True,
            text=True,
            errors="ignore",
            timeout=20,
        )
        txt = res.stdout or ""
        if len(txt.strip()) < 40:
            res2 = subprocess.run(
                ["/usr/bin/pdftotext", "-raw", "-nopgbrk", "-enc", "UTF-8", path, "-"],
                capture_output=True,
                text=True,
                errors="ignore",
                timeout=20,
            )
            if len((res2.stdout or "").strip()) > len(txt.strip()):
                txt = res2.stdout or ""
        return txt
    except Exception:
        return ""


def extract_docx_text(path: str) -> str:
    try:
        parts: List[str] = []
        with zipfile.ZipFile(path) as zf:
            if "word/document.xml" not in zf.namelist():
                return ""
            root = ET.fromstring(zf.read("word/document.xml"))
            for p_elem in root.iter():
                if p_elem.tag.endswith("}p"):
                    texts = [t.text for t in p_elem.iter() if t.tag.endswith("}t") and t.text]
                    if texts:
                        parts.append("".join(texts))
        return "\n\n".join(parts)
    except Exception:
        return ""


def extract_pptx_text(path: str) -> str:
    try:
        slides_out: List[str] = []
        with zipfile.ZipFile(path) as zf:
            slide_names = [
                n for n in zf.namelist()
                if re.fullmatch(r"ppt/slides/slide(\d+)\.xml", n)
            ]
            slide_names.sort(key=lambda n: int(re.search(r"slide(\d+)\.xml", n).group(1)))
            for idx, sname in enumerate(slide_names, 1):
                root = ET.fromstring(zf.read(sname))
                lines = [t.text.strip() for t in root.iter() if t.tag.endswith("}t") and t.text and t.text.strip()]
                note_name = f"ppt/notesSlides/notesSlide{idx}.xml"
                if note_name in zf.namelist():
                    nroot = ET.fromstring(zf.read(note_name))
                    lines.extend(t.text.strip() for t in nroot.iter() if t.tag.endswith("}t") and t.text and t.text.strip())
                if lines:
                    slides_out.append(f"[Slide {idx}]\n" + "\n".join(lines))
        return "\n\n".join(slides_out)
    except Exception:
        return ""


def extract_xlsx_text(path: str) -> str:
    try:
        with zipfile.ZipFile(path) as zf:
            if "xl/sharedStrings.xml" not in zf.namelist():
                return ""
            root = ET.fromstring(zf.read("xl/sharedStrings.xml"))
            strings = [t.text.strip() for t in root.iter() if t.tag.endswith("}t") and t.text and t.text.strip()]
            return " | ".join(strings)
    except Exception:
        return ""


def extract_html_text(raw_html: str) -> str:
    parser = _HTMLTextExtractor()
    try:
        parser.feed(html.unescape(raw_html))
        parser.close()
        return parser.get_text()
    except Exception:
        return re.sub(r"<[^>]+>", " ", raw_html)


def extract_epub_text(path: str) -> str:
    try:
        chapters: List[str] = []
        with zipfile.ZipFile(path) as zf:
            html_files = sorted(n for n in zf.namelist() if n.lower().endswith((".xhtml", ".html", ".htm")))
            for hf in html_files[:80]:
                raw = zf.read(hf).decode("utf-8", errors="ignore")
                txt = extract_html_text(raw).strip()
                if txt:
                    chapters.append(txt)
        return "\n\n".join(chapters)
    except Exception:
        return ""


def extract_mboard_text(path: str) -> str:
    try:
        data = json.loads(Path(path).read_text("utf-8", errors="ignore"))
        out: List[str] = []
        if data.get("title"):
            out.append(f"Board: {data['title']}")
        for el in data.get("elements", []) or []:
            if not isinstance(el, dict):
                continue
            content = el.get("content") or el.get("text") or ""
            if isinstance(content, str) and content.strip():
                out.append(content.strip())
        return "\n\n".join(out)
    except Exception:
        return ""


def transcript_path_for(doc_id: str) -> Path:
    safe_id = re.sub(r"[^a-zA-Z0-9_-]+", "_", doc_id.strip())
    return TRANSCRIPTS_DIR / f"{safe_id}.txt"


def classify_exam_intel(title: str, file_name: str = "") -> Tuple[bool, str]:
    hay = f"{title} {file_name}".strip()
    for label, rx in EXAM_INTEL_RULES:
        if rx.search(hay):
            return True, label
    return False, ""


def extract_item_text(item: Dict[str, Any]) -> str:
    doc_id = str(item.get("id") or "")
    if doc_id:
        tpath = transcript_path_for(doc_id)
        if tpath.is_file():
            try:
                t_raw = tpath.read_text("utf-8", errors="ignore").strip()
                if t_raw:
                    return sanitize_text(t_raw)
            except Exception:
                pass

    vcontent = item.get("virtual_content")
    if isinstance(vcontent, str) and vcontent.strip():
        return sanitize_text(vcontent)

    path = (item.get("path") or "").strip()
    if not path or not os.path.isfile(path):
        snippet = (item.get("snippet") or "").strip()
        return sanitize_text(snippet)

    ext = (item.get("extension") or "").lower().strip()
    try:
        if ext in TEXT_EXTENSIONS:
            return sanitize_text(Path(path).read_text("utf-8", errors="ignore"))
        if ext == "pdf":
            return sanitize_text(extract_pdf_text(path))
        if ext == "docx":
            return sanitize_text(extract_docx_text(path))
        if ext == "pptx":
            return sanitize_text(extract_pptx_text(path))
        if ext == "xlsx":
            return sanitize_text(extract_xlsx_text(path))
        if ext in {"html", "htm"}:
            return sanitize_text(extract_html_text(Path(path).read_text("utf-8", errors="ignore")))
        if ext == "mboard":
            return sanitize_text(extract_mboard_text(path))
        if ext == "epub":
            return sanitize_text(extract_epub_text(path))
    except Exception:
        return ""
    return ""


def atomic_write_json(path: Path, payload: Any) -> None:
    tmp = path.with_suffix(path.suffix + ".tmp")
    tmp.write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding="utf-8")
    os.chmod(tmp, 0o666)
    os.replace(tmp, path)


def build_index(force: bool = False) -> Dict[str, Any]:
    DATA_DIR.mkdir(parents=True, exist_ok=True)
    COURSES_DIR.mkdir(parents=True, exist_ok=True)
    for d in (DATA_DIR, COURSES_DIR):
        try:
            os.chmod(d, 0o777)
        except OSError:
            pass

    lock_fp = open(LOCK_FILE, "a+")
    try:
        os.chmod(LOCK_FILE, 0o666)
    except OSError:
        pass
    fcntl.flock(lock_fp.fileno(), fcntl.LOCK_EX)

    try:
        manifest_proc = subprocess.run(
            ["/usr/bin/php", str(MANIFEST_PHP)],
            capture_output=True,
            text=True,
            timeout=60,
            check=True,
        )
        manifest = json.loads(manifest_proc.stdout)
        raw_items = manifest.get("items") or []
        pulse = manifest.get("pulse") or {}

        # Load cached course JSONs so unchanged files don't need re-extraction
        cached_docs: Dict[str, Dict[str, Any]] = {}
        cached_chunks_by_doc: Dict[str, List[Dict[str, Any]]] = defaultdict(list)
        if not force and COURSES_DIR.is_dir():
            for cf in COURSES_DIR.glob("*.json"):
                try:
                    cdata = json.loads(cf.read_text("utf-8", errors="ignore"))
                    for d in cdata.get("docs", []) or []:
                        cached_docs[d["id"]] = d
                    for ch in cdata.get("chunks", []) or []:
                        cached_chunks_by_doc[ch["doc_id"]].append(ch)
                except Exception:
                    continue

        course_buckets: Dict[str, Dict[str, Any]] = {}
        catalog_docs: List[Dict[str, Any]] = []
        active_slugs = set()

        extracted_now = 0
        reused_cache = 0
        total_chunks = 0
        text_docs = 0

        for item in raw_items:
            doc_id = str(item.get("id") or "")
            if not doc_id:
                continue
            course = (item.get("course") or "General").strip() or "General"
            slug = str(item.get("course_key") or "").strip() or slugify_course(course)
            course_code = str(item.get("course_code") or "").strip()
            active_slugs.add(slug)

            if slug not in course_buckets:
                course_buckets[slug] = {
                    "course": course,
                    "slug": slug,
                    "course_code": course_code,
                    "sources": set(),
                    "docs": [],
                    "chunks": [],
                    "keyword_counts": Counter(),
                    "total_words": 0,
                    "text_doc_count": 0,
                }
            bucket = course_buckets[slug]
            for s_item in (item.get("sources") or [item.get("source") or "notak"]):
                bucket["sources"].add(str(s_item))

            updated_at = int(item.get("updated_at") or 0)
            size = int(item.get("size") or 0)
            file_hash = str(item.get("file_hash") or "")
            tpath = transcript_path_for(doc_id)
            t_sig = f"{int(tpath.stat().st_mtime)}:{tpath.stat().st_size}" if tpath.is_file() else ""
            title = str(item.get("title") or item.get("file_name") or "Untitled")
            file_name = str(item.get("file_name") or "")
            is_exam_intel, exam_intel_type = classify_exam_intel(title, file_name)
            cache_sig = f"v3:{updated_at}:{size}:{file_hash}:{slug}:{t_sig}"

            prev = cached_docs.get(doc_id)
            if (
                not force
                and prev is not None
                and prev.get("_cache_sig") == cache_sig
                and (not prev.get("has_text") or doc_id in cached_chunks_by_doc)
            ):
                doc_chunks = []
                for ch in cached_chunks_by_doc.get(doc_id, []):
                    ch_copy = dict(ch)
                    ch_copy["course"] = course
                    ch_copy["is_exam_intel"] = is_exam_intel
                    ch_copy["exam_intel_type"] = exam_intel_type
                    doc_chunks.append(ch_copy)
                word_count = int(prev.get("word_count") or 0)
                snippet = prev.get("summary_snippet") or ""
                keywords = prev.get("keywords") or []
                reused_cache += 1
            else:
                extracted = extract_item_text(item)
                word_count = len(extracted.split()) if extracted else 0
                keywords = extract_keywords(extracted, title=title, limit=12)
                snippet = sanitize_text(extracted[:360], max_chars=360) if extracted else ""
                doc_chunks = chunk_text(
                    extracted,
                    doc_id=doc_id,
                    doc_title=title,
                    course=course,
                    source=str(item.get("source_label") or item.get("source") or "notak"),
                ) if extracted else []
                for ch in doc_chunks:
                    ch["is_exam_intel"] = is_exam_intel
                    ch["exam_intel_type"] = exam_intel_type
                extracted_now += 1

            has_text = bool(doc_chunks)
            if has_text:
                text_docs += 1
                bucket["text_doc_count"] += 1
            total_chunks += len(doc_chunks)
            bucket["total_words"] += word_count
            for kw in keywords:
                bucket["keyword_counts"][kw] += 1

            doc_record = {
                "id": doc_id,
                "title": title,
                "file_name": file_name,
                "course": course,
                "course_slug": slug,
                "course_code": course_code,
                "raw_course": str(item.get("raw_course") or course),
                "source": str(item.get("source") or "notak"),
                "sources": list(item.get("sources") or [item.get("source") or "notak"]),
                "bridged_both": bool(item.get("bridged_both")),
                "source_label": str(item.get("source_label") or ""),
                "category": str(item.get("category") or "Other"),
                "extension": str(item.get("extension") or "file"),
                "size": size,
                "word_count": word_count,
                "chunk_count": len(doc_chunks),
                "has_text": has_text,
                "is_exam_intel": is_exam_intel,
                "exam_intel_type": exam_intel_type,
                "summary_snippet": snippet,
                "keywords": keywords,
                "updated_at": updated_at,
                "course_json": f"courses/{slug}.json",
                "_cache_sig": cache_sig,
            }

            bucket["docs"].append(doc_record)
            bucket["chunks"].extend(doc_chunks)

            # Lightweight copy for catalog.json (no internal cache key needed)
            cat_doc = {k: v for k, v in doc_record.items() if k != "_cache_sig"}
            catalog_docs.append(cat_doc)

        # Write one clean structured JSON file per course
        now_iso = dt.datetime.now().isoformat(timespec="seconds")
        courses_summary: List[Dict[str, Any]] = []

        # Build per-course Exam Radar helper
        priority_rank = {
            "lecturer_tips": 0,
            "past_test": 1,
            "question_bank": 2,
            "past_exam": 3,
            "course_outline": 4,
            "assignment": 5,
        }

        for slug, bucket in sorted(course_buckets.items(), key=lambda kv: (-len(kv[1]["docs"]), kv[1]["course"].lower())):
            top_kws = [w for w, _ in bucket["keyword_counts"].most_common(16)]
            intel_docs_raw = [d for d in bucket["docs"] if d.get("is_exam_intel") and d.get("has_text")]
            intel_docs_raw.sort(key=lambda d: (priority_rank.get(d.get("exam_intel_type", ""), 9), -(d.get("updated_at") or 0)))

            # Map first chunk(s) per intel doc for high-signal exam excerpts
            chunks_by_doc: Dict[str, List[Dict[str, Any]]] = defaultdict(list)
            for ch in bucket["chunks"]:
                if ch.get("is_exam_intel"):
                    chunks_by_doc[ch["doc_id"]].append(ch)

            intel_summaries: List[Dict[str, Any]] = []
            for idoc in intel_docs_raw[:8]:
                d_chunks = chunks_by_doc.get(idoc["id"], [])
                raw_join = " ".join(c.get("text", "") for c in d_chunks[:2])
                limit = 900 if idoc.get("exam_intel_type") in ("lecturer_tips", "past_test", "course_outline", "assignment") else 420
                intel_summaries.append({
                    "doc_id": idoc["id"],
                    "title": idoc["title"],
                    "intel_type": idoc.get("exam_intel_type", ""),
                    "updated_at": idoc.get("updated_at", 0),
                    "word_count": idoc.get("word_count", 0),
                    "key_excerpt": sanitize_text(raw_join[:limit], max_chars=limit),
                })

            focal_directives = COURSE_FOCAL_DIRECTIVES.get(slug, [])
            exam_radar = {
                "active": bool(intel_summaries or focal_directives),
                "intel_count": len(intel_docs_raw),
                "focal_directives": focal_directives,
                "exam_intel_docs": intel_summaries,
            }

            course_payload = {
                "schema_version": 3,
                "generated_at": now_iso,
                "course": bucket["course"],
                "slug": slug,
                "course_code": bucket["course_code"],
                "doc_count": len(bucket["docs"]),
                "text_doc_count": bucket["text_doc_count"],
                "chunk_count": len(bucket["chunks"]),
                "total_words": bucket["total_words"],
                "sources": sorted(bucket["sources"]),
                "top_keywords": top_kws,
                "exam_radar": exam_radar,
                "docs": bucket["docs"],
                "chunks": bucket["chunks"],
            }
            atomic_write_json(COURSES_DIR / f"{slug}.json", course_payload)

            courses_summary.append({
                "course": bucket["course"],
                "slug": slug,
                "course_code": bucket["course_code"],
                "doc_count": len(bucket["docs"]),
                "text_doc_count": bucket["text_doc_count"],
                "chunk_count": len(bucket["chunks"]),
                "total_words": bucket["total_words"],
                "sources": sorted(bucket["sources"]),
                "top_keywords": top_kws[:10],
                "exam_radar_active": exam_radar["active"],
                "exam_radar_count": exam_radar["intel_count"],
                "exam_radar_docs": [
                    {"doc_id": x["doc_id"], "title": x["title"], "intel_type": x["intel_type"]}
                    for x in intel_summaries
                ],
                "exam_radar_directives": focal_directives,
                "json_file": f"courses/{slug}.json",
            })

        # Remove stale course JSONs if a course disappeared
        for stale_cf in COURSES_DIR.glob("*.json"):
            if stale_cf.stem not in active_slugs:
                try:
                    stale_cf.unlink()
                except OSError:
                    pass

        catalog_payload = {
            "schema_version": 2,
            "generated_at": now_iso,
            "bridge_signature": pulse.get("signature", ""),
            "total_docs": len(catalog_docs),
            "text_docs": text_docs,
            "total_chunks": total_chunks,
            "total_courses": len(courses_summary),
            "extracted_now": extracted_now,
            "reused_cache": reused_cache,
            "courses": courses_summary,
            "docs": catalog_docs,
        }
        atomic_write_json(CATALOG_FILE, catalog_payload)
        atomic_write_json(DATA_DIR / "summary.json", {
            "schema_version": 1,
            "generated_at": now_iso,
            "total_docs": len(catalog_docs),
            "text_docs": text_docs,
            "total_chunks": total_chunks,
            "total_courses": len(courses_summary),
        })

        return {
            "ok": True,
            "generated_at": now_iso,
            "bridge_signature": pulse.get("signature", ""),
            "total_docs": len(catalog_docs),
            "text_docs": text_docs,
            "total_chunks": total_chunks,
            "total_courses": len(courses_summary),
            "extracted_now": extracted_now,
            "reused_cache": reused_cache,
        }
    finally:
        fcntl.flock(lock_fp.fileno(), fcntl.LOCK_UN)
        lock_fp.close()


def main() -> None:
    parser = argparse.ArgumentParser(description="Build iLearn structured JSON index for Cannai mRead")
    parser.add_argument("--force", action="store_true", help="Re-extract all files ignoring cache")
    args = parser.parse_args()
    res = build_index(force=args.force)
    print(json.dumps(res))


if __name__ == "__main__":
    main()
