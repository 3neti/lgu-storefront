"""Generate the two curated Companion guides from the scripts the runner loads."""

from pathlib import Path

from mkdocs.structure.files import File
import yaml


REHEARSALS = (
    ("companion-325.yaml", "companion-325.md", "₱325.00 ACME rehearsal"),
    ("companion.yaml", "companion-300.md", "₱300.00 baseline rehearsal"),
)

STAGES = {
    "welcome": "Commission the store",
    "service": "Apply and sign",
    "review-notice": "Review and approve",
    "assessment-notice": "Present the assessment and reconcile payment",
    "collection": "Record the collection and receipts",
    "authorization": "Authorize, issue, and release",
    "finished": "Complete and reset",
}

DOCUMENTS = {
    "payment_request": "Approved assessment and simulated QR Ph",
    "paid_invoice": "Paid Bagisto invoice",
    "official_receipts": "Recorded official receipt PDF",
    "issued_permit": "Released permit PDF with public verification QR",
}


def rehearsal_page(title, script):
    steps = script["steps"]
    lines = [
        f"# {title}",
        "",
        f"Follow all {len(steps)} screens in order. The actor below each title "
        "matches the role the Companion uses for that step.",
        "",
        "See the [ACME presenter guide](acme-presenter.md) for launch, playback, and reset controls.",
        "",
    ]
    for number, step in enumerate(steps, start=1):
        if step["id"] in STAGES:
            lines.extend([f'## {STAGES[step["id"]]}', ""])
        lines.extend([
            f'### {number}. {step["title"]}',
            "",
            f'**Actor** · {step["actor"]}',
            "",
            step["tutorial"].strip(),
            "",
        ])
        if step.get("ui", {}).get("playback", {}).get("pause_on_entry"):
            lines.extend(["Playback pauses here. Select **Play** when ready to continue.", ""])
        if document := step.get("show_document"):
            lines.extend([f"**On screen** · {DOCUMENTS[document]}", ""])
    return "\n".join(lines)


def on_files(files, config):
    fixtures = Path(config.config_file_path).parent / "tests" / "Fixtures" / "blank-store-commissioning"
    for source, page, title in REHEARSALS:
        script = yaml.safe_load((fixtures / source).read_text(encoding="utf-8"))
        files.append(File.generated(config, page, content=rehearsal_page(title, script)))
    return files
