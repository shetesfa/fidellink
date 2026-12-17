import sqlite3, subprocess, re, collections, sys

# usage: ingest_book.py <grade> <subject> <pdf> <db>
GRADE = int(sys.argv[1]); SUBJECT = sys.argv[2]; PDF = sys.argv[3]; DB = sys.argv[4]

def page_count():
    r = subprocess.run(['pdfinfo', PDF], capture_output=True, text=True)
    m = re.search(r'Pages:\s+(\d+)', r.stdout)
    return int(m.group(1))

def page_text(p):
    r = subprocess.run(['pdftotext', '-f', str(p), '-l', str(p), PDF, '-'],
                       capture_output=True, text=True)
    return r.stdout

STOP = set('the of and to in a is are for on with as by an be this that from or it at we you can will'.split())
def keywords(text):
    words = re.findall(r"[A-Za-z][A-Za-z\-]{2,}", text)
    freq = collections.Counter(w for w in words if w.lower() not in STOP)
    return ', '.join(w for w, _ in freq.most_common(15))

AM_NUM = {'አንድ':1,'ሁለት':2,'ሦስት':3,'አራት':4,'ዐራት':4,'አምስት':5,'ስድስት':6,'ሰባት':7,'ስምንት':8,'ዘጠኝ':9,'አስር':10,'አሥር':10}
def detect_chapter(text, current):
    m = re.search(r'\bUNIT\s+(\d{1,2})\b', text)
    if m: return f"Unit {int(m.group(1))}"
    m = re.search(r'\bUnit\s+(\d{1,2})\b', text)
    if m: return f"Unit {int(m.group(1))}"
    m = re.search(r'ምዕራፍ\s+(\S+)', text)
    if m and m.group(1) in AM_NUM: return f"Unit {AM_NUM[m.group(1)]}"
    m = re.search(r'ምዕራፍ\s+(\d{1,2})', text)
    if m: return f"Unit {int(m.group(1))}"
    return current

N = page_count()
rows = []
chapter = None
for p in range(1, N + 1):
    t = page_text(p)
    chapter = detect_chapter(t, chapter)
    content = t.strip() if t.strip() else f"Page {p} of Grade {GRADE} {SUBJECT} (G{GRADE}-{SUBJECT})"
    rows.append((GRADE, SUBJECT, p, chapter, content,
                 f'grade_{GRADE}/{SUBJECT.replace(" ", "_")}/p{p:04d}.jpg', keywords(t), 'school', None, None))

db = sqlite3.connect(DB)
db.execute("DELETE FROM textbook_pages WHERE grade=? AND subject=?", (GRADE, SUBJECT))
db.executemany(
    "INSERT INTO textbook_pages (grade,subject,page_number,chapter,content,image_path,keywords,education_level,department,college_level) VALUES (?,?,?,?,?,?,?,?,?,?)",
    rows)
db.commit()
print(SUBJECT, 'inserted', db.execute("SELECT COUNT(*) FROM textbook_pages WHERE grade=? AND subject=?", (GRADE, SUBJECT)).fetchone())
print('total pages', db.execute("SELECT COUNT(*) FROM textbook_pages").fetchone())
db.close()
