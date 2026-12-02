# Live Promotion Draw

## Scope

The draw portal is part of the existing Laravel application. It does not stream video: capture its public window/tab in the broadcasting application. No live draw is run by installation, migrations, opening pages, GET requests, or tests. Do not test prize buttons against the real campaign.

## Operator Workflow

1. Sign into the administrator panel with an active account that has `promotions.manage`.
2. Open **Promociones**, then **Portal del sorteo** on the desired campaign. The private control URL is `/promo/sorteo/control/{promotion-id}`.
3. Check the campaign's approved registration deadline and draw time. Neither date nor the legal text is changed by this feature.
4. Review every eligible ticket. Exclude test participants with a private reason. Exclusion affects all their tickets for this draw without deleting participants or coupon history. There are no automatic name-based exclusions.
5. Confirm the definitive list only after completing that review and after registrations have closed. At least three eligible tickets are required. The list cannot be edited or reset afterward.
6. Open **Abrir pantalla de transmisión**. Capture only that window/tab, not the private control or a whole desktop with participant administration visible. The random public UUID is created when the list is frozen.
7. Set a countdown between 3 and 60 seconds (default 10), confirm the real operation and draw the third prize. Wait for its reveal before drawing the second, then the first.
8. Contact winners through the existing private participant records. Public display does not establish entitlement: verify the winner's identity with their document before handing over the prize. No document uploads or automatic messages are introduced.

## Simulation Mode

**Iniciar simulación** creates a separate rehearsal in every environment, including production. It does not freeze the real list, block registrations, modify exclusions or award real prizes. If a definitive real list exists, it copies its masked ticket snapshot; otherwise it copies currently eligible, non-excluded tickets. At least three tickets are required. Rehearsals may run before the official draw date.

Both the rehearsal control and its broadcast view visibly say **SIMULACIÓN / SIN PREMIOS REALES**. The broadcast banner is not removable through presentation controls. The official real broadcast has no simulation banner. Rehearsals do not offer an unmarked or silent simulation mode.

**Reiniciar simulación desde cero** requires confirmation and a reason. It archives the old rehearsal, retains all its results and creates a new rehearsal URL with no selected prizes. The old public URL becomes an archived notice and cannot reveal another pending result. The operator must open the new rehearsal screen after a restart. Private history retains previous rehearsals; only the latest 20 links are shown on the control page.

Real draws cannot be reset through simulation endpoints. Restart parameters must identify a simulation in the same campaign. Duplicate submissions/restarts are idempotent and do not create additional replacement rounds. Rehearsal results are stored only in `promotion_draw_simulations`, not in real result tables.

## Participant Download

The private review section includes **Descargar participantes (CSV)**. The UTF-8 file has exactly three columns: ticket, protected name (first name only), and protected phone (six asterisks and three final digits). Each included ticket has its own row. Exclusions, reasons, email and full identity are never exported. Spreadsheet formula prefixes in participant-supplied text are escaped.

Before freezing, the download is labeled provisional and reflects current eligibility and exclusions. After freezing, it always exports the original definitive snapshot, including tickets that subsequently won. This is the pre-draw record, not the remaining pool for the next prize. Downloading does not freeze the list or select a winner. Only active promotion managers can access the download.

Live-state polling and private operations use separate rate-limit signatures. Refreshing the prize POST URL redirects to the private control without performing a selection.

## Prize Order

| Draw order | Prize rank | Prize |
| --- | --- | --- |
| First | 3 | Café molido + prensa francesa |
| Second | 2 | Polvo de cacao + café molido |
| Third | 1 | Caja de 10 chocolates Miskicha |

There are no alternates. Tickets, not persons, are selected: a winning ticket is removed from subsequent selections; other tickets belonging to that person remain eligible. Presence during the broadcast is not required.

## Integrity and Privacy

- Existing participation eligibility is reused: registered tickets within the campaign registration window, not reserve tickets, and active batches where applicable. Anonymized or cross-campaign participant records are not included.
- A frozen snapshot stores ticket identity, participant reference, first name and masked phone. Public endpoints use an explicit allowlist: ticket, first name and six asterisks followed by the last three phone digits. They never serialize original participant models, email, surname, full phone, private identifiers, exclusions or reasons.
- The SHA-256 fingerprint identifies the ordered frozen ticket/code/participant references. It is not a claim of externally verifiable randomness or a substitute for applicable campaign terms.
- Prize selection uses PHP `random_int` over the remaining frozen tickets, in a transaction serialized on the promotion. Unique draw/rank and draw/entry constraints prevent duplicate results.
- Results are saved before the countdown. A refresh, retry, lost response or double click returns the existing result; it cannot reroll a prize. The public API withholds the selected winner until `reveal_at`, determined by the server clock.
- Decorative ticket animation does not perform selection. Public views poll read-only state and recover the saved countdown after reload. Without connectivity they wait; they do not select or invent a winner.
- Registration is blocked once the definitive list is saved, even if campaign dates are subsequently edited. Do not change campaign eligibility or participant identity during a draw.
- Draw routes use no-store/noindex headers. Public visibility is intentional for masked broadcast information; the UUID link is not an authentication mechanism.
- This feature does not change campaign terms, prizes displayed elsewhere, registration deadlines, retention schedules, consent, coupon status, inventory or sales.

## Verification

`PromotionDrawTest` covers privacy, exclusions, immutable snapshots, authorization, countdown bounds, chronological prize order, replay safety and tickets belonging to the same person. Existing promotion/registration/admin suites remain applicable. Browser QA uses fictitious data in an isolated ignored SQLite preview, never production records.

The new migration only creates draw tables. Rollback refuses to erase existing draw or exclusion records. Deploy to test and validate the complete operator/broadcast workflow with a separate fictitious campaign before production publication. Never confirm the real production list or select a real winner as a deployment health check.
