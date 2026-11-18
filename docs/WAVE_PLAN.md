# Proposal completion — 10-wave plan

Source: `docs/PROPOSAL_GAP_ANALYSIS.md` and `docs/proposal-gap-matrix.json`.
Branch: `proposal-completion`. One commit (or more) per wave. Each wave is run as a workflow:
implement in parallel → adversarial review per task → fix → full test/typecheck gate.

Baseline before Wave 1: backend 862/864 tests pass (2 `PushTokensTest` failures — push-token route missing);
admin-web typechecks; vendor-web and partner-web fail (`firebase` not installed).

| Wave | Theme | Milestone | Main areas |
|---|---|---|---|
| 0 | Repo hygiene | pre-M2 | Untrack `.env`, SQL dumps, `node_modules`, `dist` (done) |
| 1 | Security lockdown | pre-M2 | Refund route, webhook SSRF, KYC/PII exposure, ride OTP leak, KYC storage, debug/CORS/demo creds, hardcoded keys |
| 2 | Order & ride state integrity | M2 | Dispatch eligibility, accept via state machine, admin unassign/cancel, ride OTP/status guards, busy check, inventory reservation wipe, driver doc 500, jump check, SOS |
| 3 | Payments & finance | M2 | Payment ownership/locking/order binding, refunds outside transactions, commission/settlement bugs, Money parsing, journal idempotency, wallet top-up, cash handling |
| 4 | Order rules, auth & fares | M2 | Open/hours/approval checks, variant/addon validation, stock at add, idempotency, reorder, token expiry, verified registration/email, MSG91, throttles, account deletion, zone fares/surge, ride receipt, unified ETA |
| 5 | Notifications & realtime | M2 | FCM v1 / Expo push, push-token routes, in-app inbox, all §7.2 events, Reverb channel auth & broadcasts |
| 6 | Dark stores & vendor/partner backend | M3 | Dark store entity, operator/staff roles, multi-user vendors, picking/packing statuses, vendor open/close/hours, approval enforcement, per-order/per-ride earnings, vehicles, partner documents/support |
| 7 | Customer app completion | M2 | Account deletion, settings, avatar, phone edit, wallet top-up, ride payment/receipt, reorder, reviews, support, push, realtime, remove duplicate apps |
| 8 | AI layer | M2 | Fix recommendation bugs, activity tracking, real recommendations, proactive suggestions, LLM provider abstraction, assistant & smart search, app surfaces |
| 9 | Admin panel | M3 | Live boards, ride management, payments/failed/refunds, detail pages, create/edit, dark stores UI, permission enforcement, audit log viewer |
| 10 | Native vendor & delivery apps + deployment | M3/M4 | Expo vendor app, Expo delivery/driver app (background GPS, push), Docker/CI/runbook, readme, web panel build fixes |

## Needs the owner / client (cannot be done in code)
- Rotate every credential that was ever committed (`APP_KEY`, Reverb secret, DB password, Google OAuth, SMTP, Maps, Firebase) and purge history (force-push required).
- Live accounts: Razorpay, MSG91/DLT, FCM service account, Google Maps, AI provider keys, Apple/Google developer accounts.
- Decisions listed in §8 of the gap analysis (native vs web panels, dark-store model, cash handling, branding).
