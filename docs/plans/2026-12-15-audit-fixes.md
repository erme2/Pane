# Audit fixes (15 December 2026)

A code audit of Pane `main` (43396be) found ten things to fix. Each has a ticket on the Sweegly board.
This plan gives the order. Each ticket is one small PR that says `Fixes #N` and runs the full tests,
`composer analyse` and Pint.

## Order

1. #275 (high, security): the legacy `/auth/callback` created an account for any WorkOS user. It now uses the same
   account rules as v1. Done in the PR that adds this plan.
2. #276 (high, security): link a sign-in to an account by email only when WorkOS verified it, and never replace an
   existing `workos_id`.
3. #277 (high, security): stop showing SQL and database details in CRUD error answers.
4. #282 (medium): merge the duplicated v1 and legacy sign-in code. Starts after #275. It also decides whether the
   unversioned `/auth/*` routes go; Latte only uses `/api/v1/auth/*`.
5. #278 (medium, security): pin the Swagger UI files on `/docs` and check them with integrity hashes.
6. #280 (medium): look up each table map once per request.
7. #279 (medium): run the lock and race tests on MySQL in CI. Needs a decision on CI minutes first.
8. #281 (low): delete orphaned and replaced setting images.
9. #283 (low): remove unused direct dependencies; move tinker to dev.
10. #284 (low): handle the record key `0` and unparseable dates.

## Rules

- The three high tickets come first, in any order; #275 is first because #282 builds on it.
- Every fix has a test that fails on the old code.
- Pane tickets stay on the board: Ermes moves them to Next in line, one at a time.

## Left out of the audit

Not read in depth: invitations, push subscriptions (the endpoint URL could be abused to make the server call
arbitrary addresses), personal-data cleanup and anonymisation, map saving and rule parsing, `MemberScope` and
`OwnerScope`, `ValidateAction`, the migrations and the deploy workflow. Open a ticket when one of them is audited.
