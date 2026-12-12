"""
Work out, for every book in textbooks.db, the difference between the PDF page number
(page_number) and the number PRINTED on the page. Writes data/page_offsets.json which the
Laravel TextbookAiController reads. Usage:   python compute_page_offsets.py [path/to/textbooks.db]

It looks for a lone number at the very top or bottom of each page's OCR text and votes.
A book is written only when >= 60% of the votes agree (and there are >= 8 votes).
Books it cannot decide are listed so you can check them by hand.
"""
import json, re, sqlite3, sys
from collections import Counter
from pathlib import Path

here = Path(__file__).parent
db_path = Path(sys.argv[1]) if len(sys.argv) > 1 else here / "data" / "textbooks.db"
out_path = db_path.parent / "page_offsets.json"
LONE = re.compile(r"^[\-\u2013\u2014\s]*(\d{1,3})[\-\u2013\u2014\s]*$")

con = sqlite3.connect(db_path)
books = con.execute("SELECT DISTINCT grade, subject FROM textbook_pages ORDER BY grade, subject").fetchall()
result, unsure = {}, []
for grade, subject in books:
    votes = Counter()
    for pn, content in con.execute(
        "SELECT page_number, content FROM textbook_pages WHERE grade=? AND subject=?", (grade, subject)
    ):
        lines = [l.strip() for l in (content or "").splitlines() if l.strip()]
        for l in lines[:2] + lines[-2:]:
            m = LONE.match(l)
            if m:
                off = pn - int(m.group(1))
                if 0 <= off <= 30:
                    votes[off] += 1
    total = sum(votes.values())
    if total >= 8:
        off, n = votes.most_common(1)[0]
        if n / total >= 0.6:
            result[f"{grade}|{subject}"] = off
            print(f"Grade {grade:>2} {subject:<22} offset {off:>2}  ({n}/{total} votes)")
            continue
    unsure.append((grade, subject, total))
    print(f"Grade {grade:>2} {subject:<22} UNSURE ({total} votes) - check by hand")

out_path.write_text(json.dumps(result, indent=2, ensure_ascii=False), encoding="utf-8")
print(f"\nWrote {out_path} with {len(result)} books; {len(unsure)} need a manual check.")
