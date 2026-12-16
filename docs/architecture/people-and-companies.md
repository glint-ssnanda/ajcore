# People and companies (PENDING, not started)

Parked by the owner 2026-12-16: a major change, not now. Checklist: section "People & companies" in `~/Projects/ajwp/pending.html`.

## Goal

A login is a person, not a company. A person can open several companies, and a company can have several people.

Example: PersonA has CompanyA and CompanyB. PersonA shares CompanyB with PersonB, who also has CompanyC. That is three Stripe customers, two logins and four access links.

## Model

| | What it is | Where |
|---|---|---|
| Company | The legal business: name, SOS ID, compliance, mailbox, files | AJCore, shared portal DB |
| Payer | Who is billed: subscriptions, invoices, cards | Stripe customer (or `local_*`), as today |
| Person | Who logs in: name, email, phone, photo ID | AJCore, shared portal DB |
| Access | Person, company, role | AJCore, shared portal DB |

A payer can pay for several companies, and each subscription says which company it is for. A company has one payer at a time.

### Why company and payer are separate (2026-12-16)

`cus_UcooBG85cP4iXw` is one Stripe customer named "Port Ridge Consulting LLC & JNG ELITE LLC": one person, one card, two Registered Agent subscriptions, one per LLC. If a company were the Stripe customer, it would have to be split in Stripe: subscriptions cannot move to another customer, so one would be cancelled and recreated, the card entered again, and past invoices would stay behind. With a separate payer, nothing changes in Stripe.

The start exists: `aj_portal_compliance_entities` already allows several entities per `stripe_customer_id`. Build Company from it instead of adding a second list. Its automatic sync creates one entity per customer from the business name, so a joined name ("A & B") becomes one entity. Since 2026-12-16 staff can write "A LLC && B LLC" and the sync creates one entity per company.

Proposed roles: Owner (everything, adds people), Billing (invoices and cards), Member (files, mail, requests; no billing).

## Today (checked in the code 2026-12-16)

- `aj_auth_user_mappings` has UNIQUE `user_id` and UNIQUE `stripe_customer_id`: one login is one customer, both ways. The table is local to each site.
- `relink_stripe_customer_to_user_email()` (class-ajforms-admin.php) deletes the other mappings and disables the other customer ("ambiguous email").
- The portal finds the customer through `get_current_user_stripe_customer_id()`, with separate copies in class-ajforms.php, class-ajcore-rest-api.php and AJCore-RA (compliance API, mail); the app login uses `get_stripe_customer_id_for_user()`.
- The REST versions fall back to the first customer with the login's email. Unsafe once a person has several companies.
- `get_current_user_portal_access_context()` requires the login email to match the customer's. A second person on a company would be refused.
- Files are shared by email or user (`aj_portal_file_users`), not by company.
- Works already: separate customers can share a file by assigning it to both emails.

## Stripe

- Existing customers, subscriptions, invoices and cards are not changed or moved.
- Checkout must be told the company and the payer. A new company can use the same payer (same card) or a new Stripe customer. The subscription carries the company in its metadata.
- Saved cards belong to one Stripe customer: companies under the same payer share the card, others need their own.
- The billing portal opens one payer at a time and shows all of that payer's companies: Owner and Billing only.
- One billing email per payer; it may differ from the login emails.
- "Linked Stripe Customers" (merge) stays for true duplicates, never for two payers just because one person owns both.

## Steps

1. People, companies and access tables; one person per existing login, companies from the compliance entities. List customers whose business name holds two companies, for staff to split. No visible change.
2. Replace the email lookups; check access and role on every portal request. Release 1 and 2 on their own: a mistake here shows one client another's data.
3. People tab, and a People card on each company (AJOps and wp-admin).
4. Company switcher in the portal and phone app; company-aware checkout and billing portal.
5. Files belong to the company, not an email.
6. CMRA: photo ID on the person; PMB and Form 1583 on the mailbox.

## Open questions

- Can an Owner invite people from the portal, or staff only? Suggested: staff only at first.
- Are the three roles right?
- Who gets our notification emails: everyone with access, or per person?
