# -*- coding: utf-8 -*-
import os
import re
import sqlite3
import subprocess
import sys
import time
from concurrent.futures import ThreadPoolExecutor, as_completed
from pathlib import Path

if sys.stdout.encoding != "utf-8":
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")

ROOT = Path(r"E:\EduLink-Complete")
DB_PATH = ROOT / "textbook_ai" / "data" / "textbooks.db"
IMAGES_ROOT = ROOT / "textbook_ai" / "data" / "page_images"
TESSERACT_EXE = r"E:\tesseract\tesseract.exe"
TESSDATA_DIR = r"E:\tesseract\tessdata"

TARGET_BOOKS = [
    (2, "Mathematics"),
    (3, "Mathematics"),
    (4, "Mathematics"),
    (6, "Mathematics"),
]


def ocr_image(row_id: int, grade: int, subject: str, page_no: int, img_path: Path) -> tuple[int, str]:
    if not img_path.exists():
        return (row_id, "")
    try:
        proc = subprocess.run(
            [
                TESSERACT_EXE,
                str(img_path),
                "stdout",
                "--tessdata-dir",
                TESSDATA_DIR,
                "-l",
                "amh+eng",
                "--psm",
                "6",
            ],
            capture_output=True,
            timeout=60,
        )
        text = proc.stdout.decode("utf-8", errors="replace").strip()
        # Clean stray multiple blank lines while preserving line structure
        text = re.sub(r"\n{3,}", "\n\n", text)
        return (row_id, text)
    except Exception:
        return (row_id, "")


SECTION_PATTERNS = [
    ("unit", re.compile(r"(?:ምዕራፍ|ምእራፍ|Unit|Chapter)\s*([0-9፩-፼]+(?:\.[0-9]+)?)\s*[:.\-]?\s*(.*)", re.IGNORECASE)),
    ("exercise", re.compile(r"(?:መልመጃ|ተግባር|Exercise)\s*([0-9]+(?:\.[0-9]+)*)\s*[:.\-]?\s*(.*)", re.IGNORECASE)),
    ("example", re.compile(r"(?:ምሳሌ|Example)\s*([0-9]+(?:\.[0-9]+)*)\s*[:.\-]?\s*(.*)", re.IGNORECASE)),
]


def rebuild_sections_for_books(conn: sqlite3.Connection):
    for grade, subject in TARGET_BOOKS:
        conn.execute(
            "DELETE FROM textbook_sections WHERE grade = ? AND subject = ?",
            (grade, subject),
        )
        rows = conn.execute(
            """
            SELECT page_number, content, image_path
            FROM textbook_pages
            WHERE grade = ? AND subject = ?
            ORDER BY page_number ASC
            """,
            (grade, subject),
        ).fetchall()
        inserted = 0
        for page_no, content, image_path in rows:
            if not content:
                continue
            seen_keys = set()
            for line in content.splitlines():
                line_s = line.strip()
                if len(line_s) < 4:
                    continue
                for item_type, pat in SECTION_PATTERNS:
                    m = pat.search(line_s)
                    if m:
                        item_num = m.group(1).strip()
                        key = (item_type, item_num)
                        if key in seen_keys:
                            break
                        seen_keys.add(key)
                        title = line_s[:140]
                        snippet = content[:240].replace("\n", " ").strip()
                        conn.execute(
                            """
                            INSERT INTO textbook_sections
                                (grade, subject, page_number, end_page_number, item_type, item_number, title, snippet, image_path)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                            """,
                            (grade, subject, page_no, page_no, item_type, item_num, title, snippet, image_path),
                        )
                        inserted += 1
                        break
        print(f"Rebuilt sections for Grade {grade} {subject}: {inserted} rows", flush=True)


def main():
    t0 = time.time()
    conn = sqlite3.connect(str(DB_PATH), timeout=60)
    conn.execute("PRAGMA journal_mode=WAL")

    before_stats = {}
    tasks = []
    for grade, subject in TARGET_BOOKS:
        rows = conn.execute(
            """
            SELECT id, page_number, image_path, LENGTH(COALESCE(content, ''))
            FROM textbook_pages
            WHERE grade = ? AND subject = ?
            ORDER BY page_number ASC
            """,
            (grade, subject),
        ).fetchall()
        avg_before = round(sum(r[3] for r in rows) / len(rows), 1) if rows else 0.0
        before_stats[(grade, subject)] = (len(rows), avg_before)
        for row_id, page_no, rel_img, _ in rows:
            img_path = IMAGES_ROOT / (rel_img or f"grade_{grade}/{subject}/p{page_no:04d}.jpg")
            tasks.append((row_id, grade, subject, page_no, img_path))

    print(f"Before OCR stats: {before_stats}", flush=True)
    print(f"Starting Amharic+English Tesseract OCR on {len(tasks)} pages...", flush=True)

    results = []
    workers = max(2, min(6, os.cpu_count() or 4))
    with ThreadPoolExecutor(max_workers=workers) as pool:
        futs = {pool.submit(ocr_image, *t): t[0] for t in tasks}
        for idx, fut in enumerate(as_completed(futs), 1):
            row_id, text = fut.result()
            results.append((row_id, text))
            if idx % 50 == 0 or idx == len(tasks):
                print(f"Progress: {idx}/{len(tasks)} pages OCR'd in {round(time.time() - t0, 1)}s", flush=True)

    updated = 0
    for row_id, text in results:
        if text:
            conn.execute("UPDATE textbook_pages SET content = ? WHERE id = ?", (text, row_id))
            updated += 1
    conn.commit()
    print(f"Updated {updated} rows in textbook_pages.", flush=True)

    print("Rebuilding textbook_fts...", flush=True)
    conn.execute("INSERT INTO textbook_fts(textbook_fts) VALUES('rebuild')")
    conn.commit()

    print("Rebuilding textbook_sections for target 4 books...", flush=True)
    rebuild_sections_for_books(conn)
    conn.commit()

    print("\n=== BEFORE vs AFTER SUMMARY ===", flush=True)
    for grade, subject in TARGET_BOOKS:
        cnt, avg_before = before_stats[(grade, subject)]
        avg_after = conn.execute(
            """
            SELECT ROUND(AVG(LENGTH(COALESCE(content, ''))), 1)
            FROM textbook_pages
            WHERE grade = ? AND subject = ?
            """,
            (grade, subject),
        ).fetchone()[0]
        print(f"Grade {grade} {subject} ({cnt} pages): {avg_before} -> {avg_after} chars/page", flush=True)

    conn.execute("PRAGMA wal_checkpoint(TRUNCATE)")
    conn.close()
    print(f"ALL DONE in {round(time.time() - t0, 1)}s", flush=True)


if __name__ == "__main__":
    main()
