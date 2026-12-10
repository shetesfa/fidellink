import os
import sys
import time
import sqlite3
from pathlib import Path
from concurrent.futures import ProcessPoolExecutor

os.environ["OMP_NUM_THREADS"] = "1"
os.environ["MKL_NUM_THREADS"] = "1"
os.environ["OPENBLAS_NUM_THREADS"] = "1"
os.environ["NUMEXPR_NUM_THREADS"] = "1"

sys.path.insert(0, r"E:\py_libs")

ROOT = Path(r"E:\EduLink-Complete")
DB_PATH = ROOT / "textbook_ai" / "data" / "textbooks.db"
IMAGES_ROOT = ROOT / "textbook_ai" / "data" / "page_images"
CHECKPOINT_PATH = ROOT / "textbook_ai" / "data" / ".ocr_done.txt"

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

_ocr = None

def _init_worker():
    global _ocr
    os.environ["OMP_NUM_THREADS"] = "1"
    os.environ["MKL_NUM_THREADS"] = "1"
    os.environ["OPENBLAS_NUM_THREADS"] = "1"
    os.environ["NUMEXPR_NUM_THREADS"] = "1"
    sys.path.insert(0, r"E:\py_libs")
    from rapidocr_onnxruntime import RapidOCR
    _ocr = RapidOCR(use_angle_cls=False, intra_op_num_threads=1, inter_op_num_threads=1)

def _ocr_one(task):
    row_id, img_str = task
    p = Path(img_str)
    if not p.exists():
        return (row_id, "")
    try:
        import cv2
        img = cv2.imread(str(p))
        if img is None:
            return (row_id, "")
        h, w = img.shape[:2]
        if w > 720:
            scale = 720.0 / w
            img = cv2.resize(img, (720, int(h * scale)), interpolation=cv2.INTER_AREA)
        result, _ = _ocr(img, use_det=True, use_cls=False, use_rec=True)
        if not result:
            return (row_id, "")
        text = "\n".join(item[1] for item in result if len(item) >= 2 and item[1]).strip()
        return (row_id, text)
    except Exception:
        return (row_id, "")

def main():
    t0 = time.time()
    done_ids = set()
    if CHECKPOINT_PATH.exists():
        done_ids = {
            int(line.strip())
            for line in CHECKPOINT_PATH.read_text(encoding="utf-8").splitlines()
            if line.strip().isdigit()
        }

    conn = sqlite3.connect(str(DB_PATH))
    tasks = []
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
        for row_id, page_no, rel_img, clen in rows:
            if row_id in done_ids:
                continue
            if (clen or 0) < 150:
                img_path = IMAGES_ROOT / (rel_img or f"grade_{grade}/{subject.replace(' ', '_')}/p{page_no:04d}.jpg")
                tasks.append((row_id, str(img_path)))

    print(f"Total remaining scanned pages to OCR: {len(tasks)} (already checkpointed={len(done_ids)})", flush=True)
    if not tasks:
        print("All 10 scanned books already OCR'd!", flush=True)
        return

    updated = 0
    batch_ids = []
    with ProcessPoolExecutor(max_workers=4, initializer=_init_worker) as pool:
        for idx, (row_id, text) in enumerate(pool.map(_ocr_one, tasks, chunksize=4), 1):
            if text and len(text) > 20:
                conn.execute("UPDATE textbook_pages SET content = ? WHERE id = ?", (text, row_id))
                updated += 1
            batch_ids.append(str(row_id))
            if idx % 10 == 0 or idx == len(tasks):
                conn.commit()
                with CHECKPOINT_PATH.open("a", encoding="utf-8") as f:
                    f.write("\n".join(batch_ids) + "\n")
                batch_ids.clear()
                print(f"Progress: {idx}/{len(tasks)} pages processed (updated={updated}) in {round(time.time()-t0,1)}s", flush=True)

    print("Rebuilding FTS5 index...", flush=True)
    conn.execute("INSERT INTO textbook_fts(textbook_fts) VALUES('rebuild')")
    conn.commit()
    conn.close()
    print(f"DONE! Updated {updated} pages in {round(time.time()-t0,1)}s", flush=True)

if __name__ == "__main__":
    main()
