import sqlite3, subprocess, re, collections

import sys
PDF = sys.argv[1]
DB = sys.argv[2]
N = 494

def page_text(p):
    r = subprocess.run(['pdftotext', '-f', str(p), '-l', str(p), PDF, '-'],
                       capture_output=True, text=True)
    return r.stdout

STOP = set('the of and to in a is are for on with as by an be this that from or it at we you can will'.split())
def keywords(text):
    words = re.findall(r"[A-Za-z][A-Za-z\-]{2,}", text)
    freq = collections.Counter(w for w in words if w.lower() not in STOP)
    return ', '.join(w for w, _ in freq.most_common(15))

rows = []
chapter = None
for p in range(1, N + 1):
    t = page_text(p)
    m = re.search(r'\bUNIT\s+(\d{1,2})\b', t)
    if m:
        chapter = f"Unit {int(m.group(1))}"
    content = t.strip() if t.strip() else f"Page {p} of Grade 11 Mathematics (G11-Mathematics)"
    rows.append((11, 'Mathematics', p, chapter, content,
                 f'grade_11/Mathematics/p{p:04d}.jpg', keywords(t), 'school', None, None))
    if p % 100 == 0:
        print('page', p, 'chapter', chapter)

db = sqlite3.connect(DB)
db.execute("DELETE FROM textbook_pages WHERE grade=11 AND subject='Mathematics'")
db.executemany(
    "INSERT INTO textbook_pages (grade,subject,page_number,chapter,content,image_path,keywords,education_level,department,college_level) VALUES (?,?,?,?,?,?,?,?,?,?)",
    rows)
db.commit()
print('inserted', db.execute("SELECT COUNT(*) FROM textbook_pages WHERE grade=11 AND subject='Mathematics'").fetchone())
print('total pages', db.execute("SELECT COUNT(*) FROM textbook_pages").fetchone())
db.close()
