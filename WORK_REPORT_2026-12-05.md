# Work report: deployment pipeline and Digital Orientation launch

**Period:** 3–5 December 2026
**Repositories:** `api.learn.imt` (Laravel API) and `learn.imt.new` (Next.js frontend)

## Summary

- **Deployments:** the API now deploys automatically to the cPanel VPS, and only code that passes the tests can reach production.
- **Digital Orientation:** the portal is configured to run Digital Orientation for ND and HND students, end to end. Students apply, are admitted automatically into their ND or HND cohort, pay ₦5,000 to register IMT 101, and are then registered and given access to the course on the LMS.
- **Delivery:** all code changes went through pull requests, passed CI and were deployed to production.

**One item is still open:** no payment gateway is configured in production, so students cannot pay the ₦5,000 online yet. See [Outstanding](#outstanding).

---

## 1. Deployment and repository setup

| Item | Outcome |
|---|---|
| CI/CD to cPanel | The deploy was failing because the `APP_ENV_FILE` secret was missing. That secret and `DEPLOY_PATH` were then set, and deploys succeed. |
| Branch protection on `main` | Applied once the repository was made public. Every change needs a pull request and a passing `test` check, admins included. |
| Workflow warnings (PR #6) | `deploy.yml` and `run-admin-bootstrap.yml` referred to secrets that don't exist (`BOOTSTRAP_ADMIN_PASSWORD`, `DEPLOY_PATH`). They now use `BOOTSTRAP_PASSWORD` only and a fixed deploy path, the same one deploys already used. |

Every push to `main` now runs the tests, then deploys to production. The frontend deploys to its VPS the same way.

## 2. Code changes

### Backend (`api.learn.imt`)

| PR | Change |
|---|---|
| #2 | Deleting a major program also deletes its admission steps, their form fields and applicants' progress on them. Before, they were left without a home. |
| #3 | The scheduled Moodle sync jobs read their system account from config (`SYSTEM_ACCOUNT_EMAIL`, falling back to the oldest super admin) instead of a hard-coded email. Before, the jobs were skipped silently. |
| #4 | Students of programmes without levels (certificate and foundational) now see their programme's courses on the registration page. Before, the list was empty. |
| #5 | An existing academic session can be moved to another major program, or back to institution-wide. The registration context now also returns the student's cohort. |
| #6 | Workflow secret warnings fixed (see above). |
| #7 | **Automatic admission and the course registration fee** (see section 3). |

### Frontend (`learn.imt.new`)

| PR | Change |
|---|---|
| #4 | The delete dialog says when deleting removes applicants' admission step progress. |
| #5 | Programmes can sit directly under a major program, and can be listed, edited and moved there. The cohorts screen explains how to add a cohort. |
| #6 | Sessions can be assigned to a major program from the Sessions screen. Fees can be scoped to a major program and a programme. The registration heading shows the cohort. |
| #7 | The registration page shows the unpaid registration fee with a Pay button. The fee types screen has a new "Course registration" category. The form builder offers a Cohort field. |

## 3. New features in detail

### Automatic admission

A programme whose admission process has **no admission decision step** now admits applicants automatically. As soon as the application form is submitted:

- the applicant becomes a student, with a matric number and the student role;
- the student record is filled from the form: bio-data, next of kin and passport photo;
- the student goes into the cohort they chose on the form (ND or HND);
- the application is marked approved, with "Admitted automatically" as the review note;
- their LMS account is created.

Programmes that still have a decision step work exactly as before: an admin reviews the application and makes the offer.

The cohort choice uses a new **Cohort** form field (`cohortId`). Its options are the programme's cohort codes. A cohort that doesn't belong to the chosen programme is refused.

### Course registration fee

There is a new fee category, **Course registration** (`REGISTRATION`):

- **While it is unpaid:**
  - the registration page shows "You can't register yet", with the invoice and a Pay button;
  - a student can't register courses themselves.

  An admin can still enrol the student directly.
- **When it is paid, or waived by an admin:**
  - the student is registered automatically in every compulsory course open in their semester;
  - the registration is sent to Moodle, giving them single sign-on access to the course on the LMS;
  - optional courses can then be registered as usual.

The API contract is documented in `PolyNek-API-SCHEMA/admission/AUTO_ADMISSION_AND_REGISTRATION_FEE.md`.

## 4. Digital Orientation: production configuration

All students, whether ND or HND, take one programme and one course.

| Item | Setting |
|---|---|
| Major program | Digital Orientation (`DIGITAL_ORIENTATION`) |
| Programme | Digital Orientation (`DO_PRG`), Certificate, placed directly under the major program |
| Cohorts | ND 2026-2027 (`ND-2026-2027`), HND 2026-2027 (`HND-2026-2027`), both open |
| Session | 2026/2027, scoped to Digital Orientation and active. First Semester runs 1 Nov 2026 – 31 Mar 2027. |
| Course | IMT 101 – Digital Orientation: compulsory, offered in First Semester, linked to the Moodle course (category "IMT General Studies") |
| Promotion policy | Minimum units per semester set to 0, because IMT 101 carries 0 credit units |
| Admission window | Open from 5 Dec 2026 to 31 Mar 2027 |
| Registration fee | "IMT 101 Course Registration Fee": ₦5,000, active, for this programme and session |

### The applicant's journey

1. **Choose the programme:** Digital Orientation.
2. **Fill the form:**
   - *Personal Information:* gender, date of birth, contact address.
   - *School Details:* ND or HND, department, current matric/registration number, passport photograph.
   - *Next of Kin.*
   - *Review.*
3. **Admitted:** this happens at once, with no application fee, acceptance fee or admin decision. The final screen links to Course Registration.
4. **Course Registration:** the student pays ₦5,000.
5. IMT 101 is registered automatically and the student can open it on the LMS.

These admission steps are set **for the Digital Orientation programme only**. Other programmes keep the institution's standard process.

### Moodle

- The IMT General Studies category is synced, and IMT 101 is mapped to its Moodle course.
- The overnight sync jobs run with the configured system account.
- Students reach Moodle by single sign-on from the portal. Tutors grade in Moodle and the portal reads the results back.

## 5. Quality and safety

- Every change was made on a branch, reviewed through a pull request and merged only after CI passed. The backend was merged first, then the frontend.
- New automated tests cover:
  - automatic admission into the chosen cohort;
  - refusal of a cohort from another programme;
  - programmes with a decision step still waiting for an admin;
  - registration blocked while the fee is unpaid;
  - registration after the fee is paid or waived;
  - admins still able to enrol a student;
  - moving sessions between major programs;
  - course listing for programmes without levels;
  - the scheduled jobs' system account.
- Database changes are additive and safe on live data: a nullable `cohort_id` column on applications, and a new value in the fee category list.
- The full end-to-end path in production, from a real payment to Moodle access, has not been run yet, because no payment gateway is configured.

## Outstanding

| # | Item | Owner | Detail |
|---|---|---|---|
| 1 | **Payment gateway** | Institution / admin | Production has no payment gateway. Add TransactPay or Credo under Payments settings (or set the `TRANSACTPAY_*` GitHub secrets so the next deploy configures it), then make it the default or assign it to Digital Orientation. Until then, students cannot pay the ₦5,000 online. An admin can waive a student's invoice, which still registers IMT 101. |
| 2 | First live run | Admin | Once the gateway is in place, run one real applicant through the whole journey and confirm IMT 101 opens in Moodle. |
| 3 | Next intake | Admin | For 2027/2028, add new ND and HND cohorts and update the options of the Cohort question on the School Details form. |
