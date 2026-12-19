# Insurance: requirements and plan

Status: I001 and I002 (items 1–8) code complete 2026-12-17, untested. Upload-link domain follows the property owner (user, 2026-12-17): set per owner in Settings → Insurance, e.g. MANSA SINGH LLC → intlord.com, everyone else the default (nandaandcompany.com). Domains are settings, never code.

## Scope

One place to track every insurance policy, in three groups:

| Group | Whose policy | Typical types | How it arrives |
|---|---|---|---|
| **Ours** | our own properties and companies | dwelling fire / landlord (Auto-Owners `55-…`), personal (`56-…`), commercial GL, workers comp, auto, umbrella | agent feed (API), insurance@ mailbox, manual |
| **Renters** | tenants (Rentec renters) | HO4 / renters (Lemonade, MSI, others) | upload link, insurance@ mailbox, Rentec Files |
| **Owners** | owners of properties we manage (Rentec owners) | landlord / dwelling / HO3 | upload link, insurance@ mailbox, Rentec Files |

Decisions made (user, 2026-12-17):

- PDFs are read with **text extraction and carrier rules first, and AI as a fallback** (through AJMCP). Staff confirm whatever the AI fills in.
- Sources to scan: **Rentec Files** and the **insurance@intlord.com mailbox** (PDF attachments). AJCore customer files are not scanned.
- Missing or expiring policies: **a staff list and a manual send** of the upload link. No automatic reminders for now.
- Agent feed: the agent runs his **own home-grown system and will enable an API**. We write the contract (Appendix A) and he implements it.

## Placement (same split as Finance and Telephony)

- **AJCore `modules/insurance/`** (off by default): schema in the shared portal DB (`aj_ins_*`), settings, policies, documents, the
  upload-link page, PDF text extraction and carrier rules, the agent-feed client, REST `/ops/insurance/*`. No wp-admin screens.
- **AJCore-RA**: Rentec data through filters, covering tenants (current unit, email), owners and their properties, and our own properties.
  It also imports Rentec Files marked or named Insurance, links the Insurance mail pipeline to policies, and reuses the property and policy
  matching already in `class-ra-property-match.php` and `class-ra-mail-insurance.php`.
- **AJOps `insurance` module**: every screen. The AI fallback runs here: AJOps sends the extracted text to AJMCP (`/v1/chat/completions`)
  and writes the result back to AJCore, following the AI architecture where AI runs from AJOps.
- **Owner site** for the agent API key (encryption key is per site): the Master site (ncllcagents.com), where RA and Rentec run.

## Data model (shared portal DB)

- `aj_ins_policies`: group (ours, renters, owner), carrier, policy number, type, named insured, party (`renter_id:N`, `owner_id:N` or
  none), property IDs, effective date, expiry date, premium, liability limit, dwelling limit, deductible, whether we are listed as
  interested party or additional insured, status (active, expiring, expired, cancelled, needs review), source, external ID (agent feed),
  raw data.
- `aj_ins_documents`: one PDF or image, with its policy (optional), source (upload, mailbox, rentec_file, agent, manual), source
  reference (Zoho message and attachment, Rentec account and file, link token), stored file, SHA-256 (dedupe), extracted text, parse
  status (pending, parsed, needs AI, needs review, confirmed, not a policy, failed), parsed fields and their confidence.
- `aj_ins_links`: upload links, with token, party, property, email, sent, opened, uploaded and expiry dates.
- `aj_ins_bills`: amount, due date, status (due, past due, paid) per policy, from the agent feed and the mailbox's bill and past-due emails.
- `aj_ins_sync_runs`, `aj_ins_changes`: sync history and audit.

Status is computed from the expiry date: **Expiring** within 30 days (setting), **Expired** after it. **Missing** means a current
tenant or owner has no active policy on file.

## Pending list

I001: foundation
1. [x] Module switch and settings: expiring window (30 days), required renters liability (blank = not checked), whether we must be the
   interested party, upload-link domain and expiry.
2. [x] Schema (`aj_ins_*`, CREATE TABLE IF NOT EXISTS, as in Finance).
3. [x] RA filters: tenants with current unit and email; owners with their properties; our properties.
4. [x] REST: policies list, detail, create, edit, delete; documents (upload or attach to a policy, download); parties.
5. [x] AJOps `insurance` module: tabs for Ours, Renters and Owners. Each is a list (party, property, carrier, policy number, expiry,
   status) with filters for Missing, Expiring and Expired, a policy sheet, manual add, and document upload.

I002: upload links (renters and owners)
6. [x] "Send insurance link" from the Renters and Owners lists: a private, no-login link emailed through a mail profile, with an email
   template.
7. [x] Public upload page: the policy PDF or photo plus optional carrier, policy number and expiry. Shows a thank-you and notifies staff.
8. [x] Each upload becomes a document and enters the parse queue. The link shows sent and uploaded (not opened: mail scanners open links; the Email Log shows opens).

I003: parsing
9. [ ] Text extraction in PHP with a vendored pure-PHP PDF parser (no server binaries; Hostinger safe).
10. [ ] Carrier rules: Auto-Owners, Lemonade, MSI, Steadily, ACORD 25 certificate, and a generic declarations page. Each reads the
    carrier, policy number, insured, dates, limits, interested party and address.
11. [ ] AI fallback in AJOps: documents marked "needs AI" are sent as text to AJMCP with a fixed JSON schema, and the result is written
    back as "needs review".
12. [ ] Review inbox in AJOps: parsed fields beside the PDF, with confirm or correct, match to a party and property, and create or
    update the policy.
13. [ ] Scanned PDFs or photos with no text go to "needs review" for typing in by hand. OCR is a later item.

I004: imports of existing files
14. [ ] insurance@ mailbox: PDF attachments from Insurance pipeline emails (renters proofs, declarations, certificates), backfilled
    once, then hourly. Dedupe by SHA-256.
15. [ ] Rentec Files: files marked current Insurance or named like insurance, backfilled once, then with the Rentec sync. The tenant or
    property comes from the file's holder.

I005: mailbox to policies
16. [ ] Link the pipeline's bills, past-due notices, renewals and cancellations to policies by policy number. Show the latest bill and
    past-due flag on each policy.
17. [ ] One-time assignment of the 87 Auto-Owners policies to properties. After that, every bill and renewal connects automatically.
    This was open decision 1 in `ajcore-ra/docs/research/2026-11-15-insurance-hoa-parsing.md`.

I007: insurance assistant and policy history (2026-12-18, code complete, untested)

- [x] AJMCP assistant `insurance` (repo ajmcp-assistants): a data parser, never a chat assistant. AJOps sends `ownInstructions: true`, so its own instructions and knowledge are used.
- [x] Chosen in AJOps Settings → Insurance (reserved AJMCP link `insurance-ai`); none chosen = the first connected assistant's model with the neutral task role.
- [x] Each read also returns event, notice_date, amount_due / due_date, amount_paid / paid_date / receipt_no, account_no, cancel_date (kept in `aj_ins_mail.ai`, no schema change).
- [x] `GET /ops/insurance/policies/{id}/history`, always computed (AJCore_Insurance_History): emails and files, terms with premium and paid, payments, other policies of the property (also never filed ones).
- [x] Payments: payment emails, exact Finance bank matches (insurer + bill amount, up to 45 days after due), staff entries (`POST .../payments`, in `policies.data`). An amount shared by several policies is shown but not totalled.

I006: agent feed
18. [ ] Send Appendix A to the agent. Settings: base URL, API key (encrypted, first 5 characters shown), on the owner site only.
19. [ ] Hourly sync: policies, bills and documents since the last run. Upserts by the agent's IDs, and documents enter the parse queue.
    Sync now and sync history.
20. [ ] Optional webhook from the agent, used only as a nudge that triggers a sync.

Later
21. [ ] OCR for scanned uploads.
22. [ ] Automatic reminders (30, 14 and 0 days, and at lease start). Off until the user asks.
23. [ ] Post a dated Rentec message on the tenant when a policy is confirmed. Rentec's v3 API cannot store policy data.
24. [ ] AJOpsiOS: suggest a scope and ask first.

Renters screen (user, 2026-12-17): focus on Renters first. Tiles Residential and Commercial; commercial = UPOS suites only
(units under the Suite Clients property "UPOS"); tenants of UPOS_VO, SCPB, Alliance, OPUS, Registered Agent and other commercial
properties are not listed. Policy #, insurance company, start and end are edited in the cell (a row without a policy gets one
on the first edit). Later: one merged view instead of the Renters / Owners / Ours / Uploads tabs.
Renters rows (user, 2026-12-17): one row per property, Property column first, its tenants together; Send link mails every tenant there (comma-separated To), greeting skips FNU/LNU placeholders. Link site must be set (owner or default): Send refuses instead of falling back to this site's address. From = Settings → Insurance From (insurance@intlord.com).

Properties tab (user, 2026-12-17): Owners and Ours merged into one tab, one row per building: every Rentec building except
VO / Alliance / OPUS VO / Registered Agent / Wozig programs (AJCore-RA `hidden()`); Owner column shows "Us" for owners marked
ours. A building's policy = policies filed on it, else its owner's policy filed without a property. Company policies (Ours,
no property) and unknown ones are extra rows. Old /insurance/owners and /insurance/ours redirect here.
Inbox tab (user, 2026-12-18; built, untested; replaces "Find from mail"): insurance@ emails as policies to file, renters and
buildings alike. The Mail Pipeline stays the mailbox reader (`aj_mail_items`); `aj_ins_mail` holds what was read per email.
1. `AJCore_Insurance_Mail::fetch()`: text + PDFs from Zoho, stored as documents (source email, parse_status inbox).
2. AJOps `lib/insurance/read.ts`: pdftotext, tesseract for scans (both in the Dockerfile), then AJMCP task, purpose `insurance`.
   The AI only extracts; it never gets our tenant list. `ajcore_insurance_match` (AJCore-RA) matches tenant / property.
3. Proposals are computed live against the policies on file. Ready = matched tenant by name or building + policy # + running term.
   Address fits but name differs = check while the term runs; ended = old tenant (see Old terms). Company policies always need a check.
4. Staff file (one, or all ready). Mail never cancels: cancellation / past-due notices show as alerts for 45 days.
Auto-read every hour: setting `auto_read`, off by default, 15 emails a run. Uploads have "Read with AI" too.
Hourly auto read reports to `POST /ops/insurance/inbox/auto-run`; the Inbox shows it as "Last auto read".
"Sweep again" = Zoho Sync, then reads everything except Done again (filed policies unchanged). Dots: red = not read,
orange = a file was skipped or a key fact is missing.

Rentec Files (user, 2026-12-18): same Inbox, From = Rentec. `AJCore_RA_Rentec::insurance_files()` lists, from the local copy, files
marked current insurance or named like one, attached to a tenant, property or owner; state in `aj_ins_files`. The Rentec
attachment decides the match. Former / untracked tenants' files are not listed.
Old terms (user, 2026-12-19; built, untested): an ended policy is filed too, and the property is the key. It goes on the home its
paper names, under the tenant of then: a current tenant, a former one (parties `former`), or the name on the paper when Rentec has
nobody. It stays under Old term with a File button. A former tenant's running policy, a paper without a unit and a name close to the
current tenant's stay with staff. Renters rows show "n old tenants"; the policy's history lists them.
Email photos (user, 2026-12-18): JPG, PNG, WebP, HEIC from 20 KB (smaller = signature logo), inline images left out; ImageMagick
turns them upright, then tesseract. Emails read before this need "Sweep again".
Not read yet: Rentec files with a name that does not say insurance.

## Open decisions

1. ~~Upload-link domain~~: decided 2026-12-17, per property owner (a tenant gets their unit owner's site), set in Settings; relayed to the Master, which stores the files. Each domain must run AJCore with the shared DB.
2. **Renters requirements.** The minimum liability to flag (for example $100,000), and whether "interested party: <company>" is required.
   Until set, nothing is flagged.
3. **Owners.** Whether owners must list our company as additional insured, and whether owner policies are tracked for every managed
   property or only some.

## Implementation map (I001, I002)

- AJCore `modules/insurance/`: `class-ajcore-insurance-store.php` (settings, schema `aj_ins_policies|documents|links|changes`,
  parties via filter, policy save, document files in `uploads/ajcore-insurance/` with deny-all .htaccess),
  `class-ajcore-insurance-links.php` (email preview/send, public page `?ajins=<token>` served on the Master and relayed by
  AJCore_Page_Relay from intlord.com), `class-ajcore-insurance-api.php` (REST `/ops/insurance/*`, module `insurance`, staff
  section, badge = uploads waiting), `bootstrap.php`. Loaded from `ajcore.php` after finance.
- AJCore-RA `includes/class-ra-insurance.php`: `ajcore_insurance_parties` (current tenants with unit and residential/commercial,
  owners with their homes/buildings, every home/building with its owner) from the local Rentec copy;
  `ajcore_insurance_mail_profile` = the Rentec vendor mail profile.
- AJOps: `/insurance` (Renters), `/insurance/owners`, `/insurance/ours`, `/insurance/uploads`; components in
  `src/components/insurance/`; proxy `src/app/api/insurance/[...path]` (JSON, multipart, file stream); `lib/insurance/`;
  Settings → Insurance; sidebar Insurance group (module `insurance`).
- Ours lists the properties of the Rentec owners ticked as "us" in Settings, plus company policies with no property.
- Rentec → Insurance screen removed 2026-12-17 (AJOps and wp-admin); insurance moves to AJOps Insurance. The "current insurance" mark on Rentec Files stays as an I004 import source.

## Appendix A: API contract for the agent's system (draft)

Read-only, JSON over HTTPS, `Authorization: Bearer <key>`. We poll hourly with `updated_since` (ISO 8601). Pages use `cursor`.

- `GET /policies?updated_since=&cursor=` returns `{ policies: [ { id, policy_number, carrier, line (dwelling_fire, landlord,
  homeowners, renters, commercial_gl, workers_comp, auto, umbrella, other), status (active, cancelled, non_renewed, pending),
  named_insured, insured_address, risk_addresses[], effective_date, expiration_date, premium, coverages: [ { name, limit, deductible } ],
  additional_interests: [ { name, type } ], updated_at } ], next_cursor }`
- `GET /billing?updated_since=&cursor=` returns `{ bills: [ { id, policy_id, account_number, amount_due, minimum_due, due_date,
  status (due, past_due, paid), cancel_if_unpaid_by, updated_at } ], next_cursor }`
- `GET /policies/{id}/documents` returns `{ documents: [ { id, kind (declarations, invoice, cancellation, endorsement, other),
  filename, created_at } ] }`
- `GET /documents/{id}` returns the PDF bytes.
- Optional: a POST to our webhook URL with `{ event, policy_id }` when something changes. We treat it only as a nudge to sync.
