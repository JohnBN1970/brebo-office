# Engineering approval: real HTTP session regression plan

Target: `office-independent/public/office-project.php?id=77`, POST `engineering_action=approve_answer`.
This is a test implementation specification, **not** evidence that the HTTP tests have passed.

## Preconditions
- Isolated MariaDB schema `engineering_ci` only; refuse any other database name.
- Create Office project 77, building 8, engineering memo/question with `answered_pending_review` and `answer_recorded` event by operator 101.
- Create operator accounts 101 (manage), 202 (manage), 303 (read), 404 (inactive manage), with `can_edit_crm` as required by the Office session repository.
- Create four `office_operator_sessions` records with distinct random tokens; store SHA-256 hashes only, future expiration, no revocation.
- Start an isolated PHP HTTP server on localhost with the Office test host/route and feature flags enabled. The route's host and HTTPS guards must be satisfied in the test harness without weakening production code.
- Ensure the full route's other database queries and view dependencies are satisfied; do not replace the approval controller with a stub.

## HTTP cases and expected outcomes
| Actor / request | Expected HTTP result | Persisted result |
| --- | --- | --- |
| No session cookie | 302 to login | unchanged |
| Unknown/revoked/expired session | 302 to login | unchanged |
| 101, valid CSRF, own answer | 403 | pending; no approval event |
| 303, valid CSRF, read only | 403 | pending; no approval event |
| 404, valid CSRF, inactive | 302 to login | pending; no approval event |
| 202, missing/invalid CSRF | 403 | pending; no approval event |
| 202, manipulated memo/question/building or project | 403 or 404 (422 for invalid IDs) | pending; no approval event |
| 202, valid session and CSRF, correct IDs | 303 redirect | approved; one approval event by 202 |
| 202, replay same request | 403 | still one approval event |

Each HTTP request must use its own cookie jar; never supply actor ID as a trusted POST field. Assert status, redirect, persisted question state and exact event count/actor. Verify the response contains no sensitive exception details.

## CI integration
Run after schema migration in `.github/workflows/engineering-building-checks.yml` with PHP 8.3 and isolated MariaDB. Start the server, wait for readiness, execute requests with curl, then always stop the server and clean up. Do not point test credentials at Office-test, production, or any active database.

## Implementation gate
The current MariaDB test uses direct controller calls and does not exercise HTTP or Office cookies. The HTTP suite is complete only when the real route, cookie-backed session repository, CSRF checks and audit are exercised end to end and GitHub Actions is green.
