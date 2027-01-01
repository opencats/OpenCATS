# OpenCATS CRM documentation

- [Recruiter and Manager User Guide v0.9](OpenCATS-CRM-User-Guide-v0.9.md)
- [CRM Feature Plan v0.26](OpenCATS-CRM-Feature-Plan-v0.26.md)

The current documentation covers both assisted follow-up journeys and the accepted Stage 7c completion assessment. The feature plan records the integration checks, the Low-severity submission follow-up limitation and the earlier runtime, browser and regression evidence. The previous accepted Stage 7c baseline uses schema revision 403. Stage 6 — Migration Readiness retains its separate approval gates. Stage 9 — Competitive UX Modernisation, including the benchmark and permanent UI/UX Design Guide, must be technically accepted before formal recruiter acceptance and pilot. The plan records the agreed sequencing; it does not certify subsequent local migration or UX implementation.

Earlier [plan v0.25](OpenCATS-CRM-Feature-Plan-v0.25.md), [guide v0.8](OpenCATS-CRM-User-Guide-v0.8.md), [plan v0.24](OpenCATS-CRM-Feature-Plan-v0.24.md), [guide v0.7](OpenCATS-CRM-User-Guide-v0.7.md), [plan v0.23](OpenCATS-CRM-Feature-Plan-v0.23.md), [guide v0.6](OpenCATS-CRM-User-Guide-v0.6.md) and [plan v0.22](OpenCATS-CRM-Feature-Plan-v0.22.md) remain available for historical reference.

## CRM and recruiter pilot task list

This checklist supplements the feature plan. Preserve the separate Stage 6 mapping, rehearsal, schema and production approval decisions.

- [x] Screen public fork activity for July–December 2026. Compare the 49 identified active forks with upstream and check PR history. This was a source review only.
- [ ] Complete the remaining CRM and migration readiness work. Reconcile local Stage 6 evidence with the published plan and check company activity ownership against the [existing fork proposal](https://github.com/anonymoususer72041/OpenCATS/tree/feature/company-owned-activities).
- [ ] During the Stage 9 Best of Breed review, benchmark CATS, the maintainer fork’s current interface and upstream Bootstrap alongside [NESP's daily workflow](https://github.com/NESP22/nesp-hiring-system/blob/master/docs/nesp/ADMIN_DAILY_WORKFLOW.md). Compare who owes a response, the next action, overdue work and colleague cover on representative recruiter journeys.
- [ ] Approve the design, publish the UI/UX Design Guide and implement the agreed interface across the application.
- [ ] Before the pilot, decide which fork improvements fill remaining recruiter needs. Review [interviewer scorecards](https://github.com/NESP22/nesp-hiring-system/blob/master/docs/nesp/INTERVIEWER_POOL_AND_SCORECARDS.md), questionnaire follow-up and [vacancy deadlines](https://github.com/karotu/OpenCATS/tree/add-deadline-to-listing). Record adopt, adapt or defer for each. Check attribution, licence compatibility and current upstream equivalents before reusing code.
- [ ] Test approved changes against the design guide and rehearsed migration. Complete the Stage 9 technical and competitive reassessment before formal recruiter acceptance.
- [ ] Run the recruiter pilot on the maintainer fork, resolve blockers and obtain separate production migration approval before deployment.

### Follow-up backlog outside the pilot criteria

- [ ] Compare [WTF's selective imports](https://github.com/wtfup/WTF-OpenCats/blob/master/tools/hr_import.py) with Candidate Discovery for duplicate handling, source attribution and outreach consent.
- [ ] Review [Talent Bridge submission metadata](https://github.com/tbhrc/ats-base/blob/main/adapter/src/routes.js) and [closed PR #829](https://github.com/opencats/OpenCATS/pull/829) when defining the native API in [#875](https://github.com/opencats/OpenCATS/issues/875). Cover WordPress registration, email and telephony activity.
- [ ] Evaluate NESP's [board intake](https://github.com/NESP22/nesp-hiring-system/blob/master/docs/nesp/BOARD_APPLICANT_INTAKE.md), [advertising attribution](https://github.com/NESP22/nesp-hiring-system/blob/master/docs/nesp/JOB_AD_CONTROL_CENTER.md) and [free/busy prototype](https://github.com/NESP22/nesp-hiring-system/blob/master/docs/nesp/GOOGLE_CALENDAR_FREEBUSY.md) for later integrations, including Microsoft 365 scheduling.
- [ ] Review [UTC and IANA timezone handling](https://github.com/anonymoususer72041/OpenCATS/tree/refactor/utc-storage-iana-timezone-output) before calendar integration. Include historical data and daylight-saving transitions.
- [ ] Repeat the public fork review monthly, including renamed repositories and non-default branches. Exclude previously reviewed work unless it has changed.
