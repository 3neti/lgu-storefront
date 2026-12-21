"""Generate the two curated Companion guides from the scripts the runner loads."""

from pathlib import Path

from mkdocs.structure.files import File
import yaml


REHEARSALS = (
    ("companion-325.yaml", "companion-325.md", "Split-receipt walkthrough",
     "Follow a staff-reviewed permit with separate Engineering and Treasury receipts. "
     "The simulated assessment totals ₱325.00: ₱275.00 for Treasury and ₱50.00 for Engineering. "
     "These are sample charges for this rehearsal."),
    ("companion.yaml", "companion-300.md", "Standard staff-reviewed walkthrough",
     "Follow a staff-reviewed permit with one charge and one General receipt. "
     "The ₱300.00 assessment is a sample amount for simulated checkout."),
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


ACME_SCREENSHOTS = {
    "welcome": (
        ("guided-commissioning", "Guided Commissioning with the Companion at step 1",
         "Launch the ₱325.00 script. Guided Commissioning opens in the disposable store with the movable panel at step 1."),
    ),
    "catalogue": (
        ("catalogue-import", "Bagisto catalogue import screen",
         "The rehearsal supplies the service catalogue CSV for the operator to preview and import."),
    ),
    "review-pause": (
        ("template-review-pause", "The Companion paused at template review",
         "Playback pauses before template publication. Inspect the permit specimen, then select Play to resume."),
    ),
    "submit": (
        ("application-review", "Applicant review screen before submission",
         "The applicant reviews the completed declaration and supporting documents before submitting."),
    ),
    "approval": (
        ("assessment-approval", "Assessment presented to the independent approver",
         "The approver checks the verified assessment before the payment request can be sent."),
    ),
    "payment": (
        ("simulated-qr-ph", "Approved ₱325.00 amount with the simulated QR Ph code",
         "Show the approved total and rehearsal QR. The simulator confirms the payment when the script checks its status."),
    ),
    "invoice": (
        ("paid-invoice", "Bagisto invoice showing the ₱275.00 and ₱50.00 charges",
         "The paid Bagisto invoice itemizes the Mayor’s Permit fee and the Engineering fee for a ₱325.00 total."),
    ),
    "receipt-download": (
        ("engineering-receipt", "Engineering official receipt copy for ₱50.00",
         "The first receipt page shows Engineering’s ₱50.00 allocation and TEST-OR-ENGINEERING."),
        ("treasury-receipt", "Treasury official receipt copy for ₱275.00",
         "Scroll to the second page for Treasury’s ₱275.00 allocation and TEST-OR-TREASURY."),
    ),
    "permit-download": (
        ("released-permit", "Released business permit specimen in the Companion",
         "The released permit opens from the applicant inbox and is marked for rehearsal use."),
        ("permit-or-and-qr", "Permit footer with both OR numbers and a verification QR",
         "Scroll down to show both official receipt numbers and the permit verification QR."),
    ),
    "finished": (
        ("rehearsal-finished", "Completed Companion walkthrough with Start over available",
         "At the completion screen, select Start over and confirm the reset."),
        ("start-over", "Blank Guided Commissioning at step 1 after Start over",
         "After confirming Start over, the same split-receipt script returns to blank commissioning in the same viewer tab."),
    ),
}


BASELINE_SCREENSHOTS = {
    **{step: ACME_SCREENSHOTS[step] for step in ("catalogue", "submit", "approval")},
    "welcome": (
        ("guided-commissioning", "Blank Guided Commissioning with the baseline Companion at step 1",
         "Launch the ₱300.00 baseline. Guided Commissioning opens at step 1 in a blank disposable store."),
    ),
    "payment": (
        ("simulated-qr-ph", "Approved ₱300.00 amount with the simulated QR Ph code",
         "Show the ₱300.00 assessment and simulated QR Ph. Playback checks the payment status and records the simulated confirmation."),
    ),
    "invoice": (
        ("paid-invoice", "Bagisto invoice showing one Mayor’s Permit fee of ₱300.00",
         "The paid Bagisto invoice shows the ₱300.00 Mayor’s Permit fee as a single line."),
        ("invoice-total", "Paid invoice summary with a ₱300.00 grand total",
         "The invoice grand total matches the approved assessment and the simulated payment."),
    ),
    "receipt-download": (
        ("official-receipt", "General official receipt copy for ₱300.00",
         "The official receipt PDF shows one General receipt for ₱300.00 with the number TEST-OR-MICRO."),
    ),
    "permit-download": (
        ACME_SCREENSHOTS["permit-download"][0],
        ("permit-or-and-qr", "Permit footer with TEST-OR-MICRO and the verification QR",
         "Scroll down to show the official receipt number and the permit verification QR."),
    ),
    "finished": (
        ACME_SCREENSHOTS["finished"][0],
        ("start-over", "Blank Guided Commissioning after resetting the baseline rehearsal",
         "After confirming Start over, the same standard staff-reviewed script returns to blank commissioning in the same viewer tab."),
    ),
}

SCREENSHOTS = {
    "companion-325.md": ACME_SCREENSHOTS,
    "companion-300.md": BASELINE_SCREENSHOTS,
}


def rehearsal_page(title, summary, script, screenshots, asset_directory):
    steps = script["steps"]
    lines = [
        f"# {title}",
        "",
        summary,
        "",
        f"Follow all {len(steps)} screens in order. The actor below each title "
        "matches the role the Companion uses for that step.",
        "",
        "See the [ACME presenter guide](acme-presenter.md) for launch, playback, and reset controls.",
        "",
    ]
    if asset_directory == "companion-325":
        lines.extend([
            "In ACME Guided Commissioning, select **Split-receipt walkthrough** and choose "
            "**Launch Walkthrough Companion**. Select **Play** to run the demo. "
            "At **Review the template before publishing**, inspect the specimen and select **Play** "
            "again. After the receipts and permit, choose **Start over → Confirm start over**. "
            "The same script opens at blank commissioning. Keep the live pilot and live QR Ph off.",
            "",
        ])
    else:
        lines.extend([
            "In ACME Guided Commissioning, select **Standard staff-reviewed walkthrough** and choose "
            "**Launch Walkthrough Companion**. Select **Play** to run from catalogue import through "
            "staff approval, simulated QR Ph, the paid invoice, the General receipt, and permit release. "
            "Playback continues through template review and stops at completion. "
            "Choose **Start over → Confirm start over** to reopen the same script at blank commissioning "
            "in the same tab. Keep the live pilot and live QR Ph off.",
            "",
        ])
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
        for filename, alt, caption in screenshots.get(step["id"], ()):
            lines.extend([
                '<figure markdown="1">',
                "",
                f"![{alt}](assets/{asset_directory}/{filename}.webp){{ loading=lazy }}",
                "",
                f"<figcaption>{caption}</figcaption>",
                "",
                "</figure>",
                "",
            ])
    return "\n".join(lines)


def on_files(files, config):
    fixtures = Path(config.config_file_path).parent / "tests" / "Fixtures" / "blank-store-commissioning"
    for source, page, title, summary in REHEARSALS:
        script = yaml.safe_load((fixtures / source).read_text(encoding="utf-8"))
        screenshots = SCREENSHOTS[page]
        unknown_steps = screenshots.keys() - {step["id"] for step in script["steps"]}
        if unknown_steps:
            raise ValueError(f"Screenshot captions reference unknown rehearsal steps: {sorted(unknown_steps)}")
        content = rehearsal_page(title, summary, script, screenshots, Path(page).stem)
        files.append(File.generated(config, page, content=content))
    return files
