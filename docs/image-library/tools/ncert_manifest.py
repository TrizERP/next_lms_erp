"""Build the manifest of NCERT chapter figures that `php artisan image-library:import-ncert` imports, and reconcile it against the book.

    python -I docs/image-library/tools/ncert_manifest.py <raw-output-root> <out-manifest.json>

<raw-output-root> is the kept MinerU output, e.g. D:/pdf-extraction-keep/backend/output. Each job folder holds the extractor's
input_content_list.json (the figures with their real captions) and input_origin.pdf (the NCERT chapter itself).

WHY THIS IS A SEPARATE STEP. PHP here cannot read a PDF. The PDF's own text layer is also the one source that is independent of the
extractor's layout model, so it is used for two things: the PRINTED figure numbers (to say which figures the extractor missed) and
the page each caption is printed on (a better page for a credit than the extractor's page index, which disagreed on 2 of 151).

It reads only. Run python in isolated mode (-I): the PDFs are untrusted input.
"""
import json
import os
import re
import sys

import fitz  # PyMuPDF

HERE = os.path.dirname(os.path.abspath(__file__))
NUM = re.compile(r"^\s*(?:Figure|Fig\.?)\s*(\d{1,2}\.\d{1,2})\b\.?\s*(.*)$", re.I | re.S)


def key(number):
    return tuple(int(x) for x in number.split("."))


def main(root, out_path):
    jobs = json.load(open(os.path.join(HERE, "ncert_jobs.json"), encoding="utf-8"))["jobs"]
    manifest = {"source": "NCERT Class 10 chapter PDFs, via the kept MinerU output", "chapters": {}, "figures": []}

    for job, chapter in jobs.items():
        base = f"{root}/{job}/pass_auto/input/auto"
        if not os.path.isfile(f"{base}/input_content_list.json") or not os.path.isfile(f"{base}/input_origin.pdf"):
            print(f"{chapter['subject']} ch{chapter['chapter_number']}: raw files missing, skipped")
            continue
        content = json.load(open(f"{base}/input_content_list.json", encoding="utf-8"))
        pdf = fitz.open(f"{base}/input_origin.pdf")

        printed = {}  # figure number -> 0-based PDF page whose text layer has a caption line starting with it
        for page_no, page in enumerate(pdf):
            for line in page.get_text().splitlines():
                m = NUM.match(line)
                if m and m.group(1) not in printed:
                    printed[m.group(1)] = page_no

        seen, no_picture, uncaptioned = set(), [], 0
        for block in content:
            if block.get("type") != "image":
                continue
            caption = re.sub(r"\s+", " ", " ".join(block.get("img_caption") or [])).strip()
            m = NUM.match(caption)
            if not m:
                uncaptioned += 1
                continue
            number, description = m.group(1), m.group(2).strip()
            path = block.get("img_path") or ""
            if not path or not os.path.isfile(f"{base}/{path}"):
                no_picture.append(number)  # a caption whose picture was not kept is a gap, not a recovered figure
                continue
            if number in seen:
                continue
            seen.add(number)
            manifest["figures"].append({
                "job": job, "number": number, "description": description, "file": f"{base}/{path}", "file_name": os.path.basename(path),
                # The page the caption is PRINTED on in the PDF (1-based), falling back to the extractor's own page index.
                "page": (printed[number] if number in printed else block.get("page_idx", 0)) + 1,
                "page_from_pdf_text": number in printed,
            })

        printed_numbers = sorted(printed, key=key)
        manifest["chapters"][job] = {
            **chapter, "pdf_pages": len(pdf), "printed_figures": printed_numbers, "recovered": sorted(seen, key=key),
            "missing": [n for n in printed_numbers if n not in seen], "not_printed": [n for n in sorted(seen, key=key) if n not in printed],
            "caption_without_picture": no_picture, "uncaptioned_image_blocks": uncaptioned,
        }
        c = manifest["chapters"][job]
        print(f"{chapter['subject'][:4]} ch{chapter['chapter_number']:<2} {chapter['title'][:32]:<32} printed={len(printed_numbers):<3} "
              f"recovered={len(seen):<3} missing={c['missing']} not_printed={c['not_printed']}")

    json.dump(manifest, open(out_path, "w", encoding="utf-8"), ensure_ascii=False, indent=1)
    printed_total = sum(len(c["printed_figures"]) for c in manifest["chapters"].values())
    print(f"\n{len(manifest['figures'])} figures recovered of {printed_total} printed in these {len(manifest['chapters'])} chapters -> {out_path}")


if __name__ == "__main__":
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    main(sys.argv[1].rstrip("/\\"), sys.argv[2])
