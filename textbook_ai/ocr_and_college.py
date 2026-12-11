import os
import re
import sys
import time
import sqlite3
from pathlib import Path

sys.path.insert(0, r"E:\py_libs")

import fitz  # PyMuPDF
from rapidocr_onnxruntime import RapidOCR

ROOT = Path(r"E:\EduLink-Complete")
DB_PATH = ROOT / "textbook_ai" / "data" / "textbooks.db"
IMAGES_ROOT = ROOT / "textbook_ai" / "data" / "page_images"
COLLEGE_ROOT = ROOT / "text books" / "collage books"

SCANNED_BOOKS = [
    (2, "Mathematics"),
    (3, "Mathematics"),
    (4, "Mathematics"),
    (6, "Mathematics"),
    (7, "Mathematics"),
    (8, "Arts"),
    (9, "English"),
    (11, "English"),
    (12, "Biology"),
    (12, "Mathematics"),
]


def ensure_college_columns(conn: sqlite3.Connection):
    cols = {r[1] for r in conn.execute("PRAGMA table_info(textbook_pages)").fetchall()}
    if "education_level" not in cols:
        conn.execute("ALTER TABLE textbook_pages ADD COLUMN education_level TEXT DEFAULT 'school'")
    if "department" not in cols:
        conn.execute("ALTER TABLE textbook_pages ADD COLUMN department TEXT")
    if "college_level" not in cols:
        conn.execute("ALTER TABLE textbook_pages ADD COLUMN college_level TEXT")
    conn.commit()


def ocr_image(ocr: RapidOCR, img_path: Path) -> str:
    if not img_path.exists():
        return ""
    try:
        result, _ = ocr(str(img_path))
        if not result:
            return ""
        lines = [item[1] for item in result if len(item) >= 2 and item[1]]
        return "\n".join(lines).strip()
    except Exception as e:
        return ""


def process_10_scanned_books(conn: sqlite3.Connection, ocr: RapidOCR):
    print("\n=== PART 1: OCR 10 Scanned Textbooks ===")
    updated = 0
    for grade, subject in SCANNED_BOOKS:
        rows = conn.execute(
            """
            SELECT id, page_number, image_path, LENGTH(content) as clen
            FROM textbook_pages
            WHERE grade = ? AND subject = ?
            ORDER BY page_number ASC
            """,
            (grade, subject),
        ).fetchall()
        need_ocr = [r for r in rows if (r[3] or 0) < 150]
        print(f"G{grade} {subject}: {len(need_ocr)}/{len(rows)} pages need OCR")
        for idx, (row_id, page_no, rel_img, _) in enumerate(need_ocr, 1):
            img_path = IMAGES_ROOT / (rel_img or f"grade_{grade}/{subject.replace(' ', '_')}/p{page_no:04d}.jpg")
            text = ocr_image(ocr, img_path)
            if text and len(text) > 20:
                conn.execute("UPDATE textbook_pages SET content = ? WHERE id = ?", (text, row_id))
                updated += 1
            if idx % 25 == 0 or idx == len(need_ocr):
                conn.commit()
                print(f"  G{grade} {subject}: {idx}/{len(need_ocr)} done (updated={updated})")
    conn.commit()
    print(f"Part 1 complete! Total pages updated with OCR: {updated}")


def parse_college_meta(pdf_path: Path):
    rel = pdf_path.relative_to(COLLEGE_ROOT)
    dept = rel.parts[0]
    fname = pdf_path.name
    m = re.match(r"^(level[1-5])\s+(.+)\.pdf$", fname, re.I)
    if m:
        c_level = m.group(1).lower()
        module_title = m.group(2).strip(" _")
    else:
        c_level = "level1"
        for p in rel.parts:
            lm = re.search(r"level\s*([1-5])", p, re.I)
            if lm:
                c_level = f"level{lm.group(1)}"
                break
        module_title = pdf_path.stem.strip(" _")
    level_num = int(c_level[-1])  # 1..4
    pseudo_grade = 12 + level_num  # 13=L1, 14=L2, 15=L3, 16=L4
    slug = re.sub(r"[^a-zA-Z0-9]+", "_", module_title).strip("_")[:50]
    return dept, c_level, pseudo_grade, module_title, slug


def process_college_books(conn: sqlite3.Connection, ocr: RapidOCR | None):
    print("\n=== PART 2: Extract 268 College PDFs ===")
    pdfs = sorted(COLLEGE_ROOT.rglob("*.pdf"))
    print(f"Found {len(pdfs)} college PDFs.")
    inserted_pages = 0

    for b_idx, pdf_path in enumerate(pdfs, 1):
        dept, c_level, pseudo_grade, module_title, slug = parse_college_meta(pdf_path)
        subject_label = f"{dept} - {module_title}"

        existing = conn.execute(
            "SELECT COUNT(*) FROM textbook_pages WHERE grade = ? AND subject = ? AND education_level = 'college'",
            (pseudo_grade, subject_label),
        ).fetchone()[0]
        if existing > 0:
            continue

        out_dir = IMAGES_ROOT / "college" / dept / c_level / slug
        out_dir.mkdir(parents=True, exist_ok=True)

        try:
            doc = fitz.open(str(pdf_path))
        except Exception as e:
            print(f"  [SKIP] {pdf_path.name}: {e}")
            continue

        for p_idx in range(len(doc)):
            page_no = p_idx + 1
            page = doc[p_idx]
            text = (page.get_text("text") or "").strip()

            img_file = out_dir / f"p{page_no:04d}.jpg"
            rel_img = f"college/{dept}/{c_level}/{slug}/p{page_no:04d}.jpg"

            if not img_file.exists():
                pix = page.get_pixmap(dpi=130)
                pix.save(str(img_file), "JPEG", jpg_quality=80)

            if len(text) < 80 and ocr is not None:
                ocr_txt = ocr_image(ocr, img_file)
                if len(ocr_txt) > len(text):
                    text = ocr_txt

            if not text:
                text = f"{dept} {c_level} {module_title} page {page_no}"

            conn.execute(
                """
                INSERT INTO textbook_pages
                    (grade, subject, page_number, chapter, content, image_path, education_level, department, college_level)
                VALUES (?, ?, ?, ?, ?, ?, 'college', ?, ?)
                """,
                (pseudo_grade, subject_label, page_no, f"{c_level.upper()} | {module_title}", text, rel_img, dept, c_level),
            )
            inserted_pages += 1

        doc.close()
        conn.commit()
        if b_idx % 10 == 0 or b_idx == len(pdfs):
            print(f"  College PDFs: {b_idx}/{len(pdfs)} processed (pages inserted={inserted_pages})")


def rebuild_fts(conn: sqlite3.Connection):
    print("\n=== Rebuilding FTS5 index ===")
    conn.execute("INSERT INTO textbook_fts(textbook_fts) VALUES('rebuild')")
    conn.commit()
    print("FTS5 rebuild complete!")


def main():
    mode = sys.argv[1] if len(sys.argv) > 1 else "all"
    t0 = time.time()
    conn = sqlite3.connect(str(DB_PATH))
    ensure_college_columns(conn)
    ocr = None if mode == "college_fast" else RapidOCR()

    if mode in ("all", "scanned"):
        process_10_scanned_books(conn, ocr)
    if mode in ("all", "college", "college_fast"):
        process_college_books(conn, ocr)

    rebuild_fts(conn)
    conn.close()
    print(f"\nALL DONE in {round(time.time() - t0, 1)}s")


if __name__ == "__main__":
    main()
