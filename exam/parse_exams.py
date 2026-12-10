import re
import sqlite3
from pathlib import Path
import fitz

ROOT = Path(r"E:\EduLink-Complete\exam")
OUT_DB = ROOT / "data" / "exams.db"
OUT_DB.parent.mkdir(parents=True, exist_ok=True)


def init_db(conn: sqlite3.Connection) -> None:
    conn.executescript(
        """
        DROP TABLE IF EXISTS exam_questions;
        DROP TABLE IF EXISTS exams;

        CREATE TABLE exams (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            grade INTEGER NOT NULL,
            year_ec INTEGER NOT NULL,
            subject TEXT NOT NULL,
            exam_type TEXT NOT NULL,
            region TEXT,
            title TEXT NOT NULL,
            source_file TEXT NOT NULL,
            time_limit_minutes INTEGER NOT NULL DEFAULT 120,
            total_questions INTEGER NOT NULL DEFAULT 0,
            has_answers INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE exam_questions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            exam_id INTEGER NOT NULL,
            question_number INTEGER NOT NULL,
            question_text TEXT NOT NULL,
            option_a TEXT,
            option_b TEXT,
            option_c TEXT,
            option_d TEXT,
            correct_answer TEXT,
            explanation TEXT,
            FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE
        );

        CREATE INDEX idx_exams_grade_year ON exams(grade, year_ec);
        CREATE INDEX idx_questions_exam ON exam_questions(exam_id, question_number);
        """
    )


def extract_pdf_text(pdf_path: Path) -> str:
    doc = fitz.open(str(pdf_path))
    parts = []
    for page in doc:
        parts.append(page.get_text("text"))
    doc.close()
    return "\n".join(parts)


def parse_questions(text: str) -> tuple[list[dict], int]:
    # Detect time allowed
    time_match = re.search(r"Time allowed:\s*(\d+)\s*min", text, re.IGNORECASE)
    time_limit = int(time_match.group(1)) if time_match else 120

    # Clean common headers/footers
    lines = []
    for raw in text.splitlines():
        s = raw.strip()
        if not s:
            continue
        if s in ("Temari.et", "MARKING KEY — CONFIDENTIAL", "Name", "Grade", "ID No.", "Date"):
            continue
        if s.startswith("temari.et/") or s.startswith("Answers, explanations and timed practice"):
            continue
        lines.append(s)
    cleaned = "\n".join(lines)

    # Split into question blocks starting with "<num>." on its own line or before text
    q_pattern = re.compile(r"(?:^|\n)(\d{1,3})\.\s*\n?(.*?)(?=(?:\n\d{1,3}\.\s*(?:\n|[A-Z“\"'(\[]))|\Z)", re.DOTALL)
    questions = []
    seen_nums = set()

    for m in q_pattern.finditer(cleaned):
        q_num = int(m.group(1))
        if q_num in seen_nums or q_num > 200:
            continue
        block = m.group(2).strip()

        # Must contain at least option A and B to be a valid MCQ
        opt_a_match = re.search(r"(?:^|\n)A[\.\)]\s*✓?(.*?)(?=\nB[\.\)])", block, re.DOTALL)
        opt_b_match = re.search(r"\nB[\.\)]\s*✓?(.*?)(?=\nC[\.\)])", block, re.DOTALL)
        opt_c_match = re.search(r"\nC[\.\)]\s*✓?(.*?)(?=\nD[\.\)]|\nAnswer:|\Z)", block, re.DOTALL)
        opt_d_match = re.search(r"\nD[\.\)]\s*✓?(.*?)(?=\nAnswer:|\Z)", block, re.DOTALL)

        if not (opt_a_match and opt_b_match):
            continue

        seen_nums.add(q_num)
        q_text = block[: opt_a_match.start()].strip()
        # Strip "(1)" point marker at end of question text
        q_text = re.sub(r"\n?\(\d+\)\s*$", "", q_text).strip()

        opt_a = opt_a_match.group(1).strip()
        opt_b = opt_b_match.group(1).strip()
        opt_c = opt_c_match.group(1).strip() if opt_c_match else None
        opt_d = opt_d_match.group(1).strip() if opt_d_match else None

        # Extract Answer & Explanation
        ans_match = re.search(r"\nAnswer:\s*([A-D])\b(.*)", block, re.DOTALL)
        correct = None
        explanation = None
        if ans_match:
            correct = ans_match.group(1).strip()
            exp_raw = ans_match.group(2).strip()
            if exp_raw:
                explanation = exp_raw
        else:
            # Check for checkmark ✓ in options
            for letter, raw_seg in [
                ("A", block[opt_a_match.start():opt_b_match.start()]),
                ("B", block[opt_b_match.start():(opt_c_match.start() if opt_c_match else len(block))]),
                ("C", block[opt_c_match.start():(opt_d_match.start() if opt_d_match else len(block))] if opt_c_match else ""),
                ("D", block[opt_d_match.start():] if opt_d_match else ""),
            ]:
                if "✓" in raw_seg:
                    correct = letter
                    break

        questions.append(
            {
                "question_number": q_num,
                "question_text": q_text,
                "option_a": opt_a,
                "option_b": opt_b,
                "option_c": opt_c,
                "option_d": opt_d,
                "correct_answer": correct,
                "explanation": explanation,
            }
        )

    return questions, time_limit


def collect_exam_files() -> list[dict]:
    pdfs = sorted(ROOT.rglob("*.pdf"))
    grouped: dict[tuple, list[Path]] = {}

    for p in pdfs:
        rel = p.relative_to(ROOT)
        parts = rel.parts
        grade_str = parts[0]  # grade-6, grade-8, grade-12
        grade = int(grade_str.split("-")[1])

        name = p.stem
        # Extract year
        year_m = re.search(r"(201[5-8])", str(rel))
        year_ec = int(year_m.group(1)) if year_m else 2015

        # Normalize base key to pair Answer-Key and Question PDFs
        base_name = re.sub(r"(_FULL)?_(Answer-Key|Question)$", "", name, flags=re.IGNORECASE)
        base_name = re.sub(r"_Answer-Key$", "", base_name, flags=re.IGNORECASE)
        key = (grade, year_ec, base_name, str(p.parent))
        grouped.setdefault(key, []).append(p)

    selected = []
    for (grade, year_ec, base_name, parent_dir), files in sorted(grouped.items()):
        # Priority: FULL_Answer-Key > Answer-Key > FULL_Question > Question > single PDF
        def priority(path: Path) -> int:
            s = path.stem.lower()
            if "full_answer-key" in s:
                return 0
            if "answer-key" in s:
                return 1
            if "full_question" in s:
                return 2
            if "question" in s:
                return 3
            return 4

        best = min(files, key=priority)
        exam_type = "model" if ("model" in str(best).lower() or grade in (6, 8) and "model" in best.stem.lower()) else "real"
        if grade == 8 and year_ec >= 2016 and "citizenship" not in base_name.lower():
            exam_type = "model"
        if grade == 6 and "real" not in str(best).lower():
            exam_type = "model"

        # Clean subject name
        subj = base_name
        subj = re.sub(r"^201[5-8]-EC-", "", subj, flags=re.IGNORECASE)
        subj = re.sub(r"-MODEL$", "", subj, flags=re.IGNORECASE)
        subj = re.sub(r"-(Addis-Ababa-Bureau|Arada|Lideta|Yeka|Kolfe-Keraniyo)$", "", subj, flags=re.IGNORECASE)
        subj = subj.replace("-", " ").replace("_", " ").strip()

        region = None
        for r in ["Yeka", "Arada", "Lideta", "Kolfe-Keraniyo", "Addis Ababa"]:
            if r.lower().replace("-", " ") in str(best).lower().replace("-", " "):
                region = r
                break

        title = f"Grade {grade} {subj} ({year_ec} E.C. {exam_type.title()})"
        selected.append(
            {
                "grade": grade,
                "year_ec": year_ec,
                "subject": subj,
                "exam_type": exam_type,
                "region": region,
                "title": title,
                "path": best,
            }
        )
    return selected


def main() -> None:
    conn = sqlite3.connect(str(OUT_DB))
    init_db(conn)
    exams = collect_exam_files()

    total_exams = 0
    total_questions = 0
    for ex in exams:
        text = extract_pdf_text(ex["path"])
        questions, time_limit = parse_questions(text)
        if not questions:
            continue

        has_answers = 1 if any(q["correct_answer"] for q in questions) else 0
        cur = conn.execute(
            """
            INSERT INTO exams (grade, year_ec, subject, exam_type, region, title, source_file, time_limit_minutes, total_questions, has_answers)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            """,
            (
                ex["grade"],
                ex["year_ec"],
                ex["subject"],
                ex["exam_type"],
                ex["region"],
                ex["title"],
                str(ex["path"].relative_to(ROOT)),
                time_limit,
                len(questions),
                has_answers,
            ),
        )
        exam_id = cur.lastrowid
        conn.executemany(
            """
            INSERT INTO exam_questions (exam_id, question_number, question_text, option_a, option_b, option_c, option_d, correct_answer, explanation)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            """,
            [
                (
                    exam_id,
                    q["question_number"],
                    q["question_text"],
                    q["option_a"],
                    q["option_b"],
                    q["option_c"],
                    q["option_d"],
                    q["correct_answer"],
                    q["explanation"],
                )
                for q in questions
            ],
        )
        total_exams += 1
        total_questions += len(questions)

    conn.commit()
    conn.close()
    print(f"Parsed {total_exams} exams with {total_questions} questions into {OUT_DB}")


if __name__ == "__main__":
    main()
