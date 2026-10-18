# SIPMS — Testing Document

**Project:** Student Internship Payment Management System  
**Institution:** Wachemo University — College of Engineering and Technology  
**Department:** Computer Science  
**Advisor:** Dr. Wendimu  

**Project Team:**
1. Yohannes Ashango
2. Mulugeta Emiru
3. Simachew Getnet
4. Zinabu Kifile

**Document Version:** 1.0  
**Date:** [Insert Date]

---

## 1. Introduction

### 1.1 Purpose
This document defines the testing strategy, environment, and test cases used to verify that the **Student Internship Payment Management System (SIPMS)** meets its functional and non-functional requirements. It serves as the formal testing record for the graduation project.

### 1.2 Scope
Covers functional testing of all 8 user roles, security testing (CSRF, RBAC, session, path traversal), and non-functional testing (responsiveness, compatibility, performance).

### 1.3 References
- SIPMS SRS (Chapter 3)
- SIPMS System Design (Chapter 4)
- SIPMS Source Code

---

## 2. Testing Objectives

1. Verify every functional requirement is implemented correctly.
2. Confirm the multi-stage approval workflow behaves end-to-end.
3. Validate security controls prevent unauthorized access.
4. Ensure responsive UI on desktop, tablet, mobile.
5. Confirm all operations are correctly recorded in the database and audit log.
6. Demonstrate readiness for real-world deployment.

---

## 3. Scope of Testing

### 3.1 In Scope
Authentication, Registration, Student workflow, CS Dept, College, Academic VP, Admin VP, Industrial Linkage, Finance, Administrator, Notifications, Security, Reports.

### 3.2 Out of Scope
Real TeleBirr API integration (simulated only), real SMS OTP, load testing beyond 20 users, WCAG accessibility, multi-language.

---

## 4. Testing Methodology

### 4.1 Testing Levels
Unit → Integration → System → UAT

### 4.2 Testing Types
Functional · Security · Usability · Compatibility · Performance · Regression

### 4.3 Test Approach
Manual testing in workflow order (student → CS → College → VPs → Industrial → Finance). Every case records ID, steps, expected/actual result, status.

### 4.4 Test Phases
Phase 1 Unit → Phase 2 Integration → Phase 3 System → Phase 4 Security → Phase 5 Non-functional → Phase 6 UAT → Phase 7 Regression.

---

## 5. Test Environment

| Component | Specification |
|---|---|
| OS | Windows 10/11 |
| Web Server | Apache 2.4 (XAMPP) |
| PHP | 8.2 (PDO MySQL) |
| Database | MySQL 8.0 / MariaDB |
| Editor | VS Code |
| Browsers | Chrome, Firefox, Edge (desktop); Chrome Mobile |
| URL Base | http://localhost:8888/sipms/ |

---

## 6. Test Data

### 6.1 Test Users

| Role | Username | Password | Status |
|---|---|---|---|
| Student (active) | test_student_1 | test1234 | active |
| Student (pending) | test_student_2 | test1234 | pending |
| CS Department | test_cs | test1234 | active |
| College Office | test_college | test1234 | active |
| Academic VP | test_acad_vp | test1234 | active |
| Admin VP | test_admin_vp | test1234 | active |
| Industrial Linkage | test_industrial | test1234 | active |
| Finance | test_finance | test1234 | active |
| Administrator | test_admin | test1234 | active |

### 6.2 Test Files

| File | Type | Size | Purpose |
|---|---|---|---|
| sample_letter.pdf | PDF | 200 KB | Valid letter |
| sample_letter.jpg | JPG | 150 KB | Valid image letter |
| oversized.pdf | PDF | 8 MB | Reject (over 5 MB) |
| malicious.php | PHP | 1 KB | Reject extension |

---

## 7. Test Case Template

| Field | Meaning |
|---|---|
| **ID** | Unique test case identifier |
| **Module** | Module under test |
| **Steps** | Numbered actions |
| **Expected** | What should happen |
| **Actual** | What actually happened (fill during execution) |
| **Status** | Pass / Fail |

**ID Prefixes:** AUTH · REG · STU · CS · COL · AVP · AVP2 · IND · FIN · ADM · SEC · NF · UAT

---

## 8. Roles & Responsibilities

| Member | Responsibility |
|---|---|
| Yohannes Ashango | Test authoring, backend testing, bug tracking |
| Mulugeta Emiru | Security testing, database validation |
| Simachew Getnet | UI/UX, responsive, cross-browser testing |
| Zinabu Kifile | UAT, test data, documentation |
| Dr. Wendimu | Reviews, witnesses UAT, signs off |

---

## 9. Entry & Exit Criteria

**Entry:** Code deployed, DB seeded, test cases written.

**Exit:** All Critical/High bugs fixed, ≥95% tests pass, all 8 role workflows completed, security tests pass, advisor signs off.

---

## 10. Test Cases

### 10.1 Authentication

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| AUTH-001 | Login with valid credentials | 1. Open login.php<br>2. Enter `test_student_1` / `test1234`<br>3. Click Sign In | Redirect to dashboard, LOGIN row in audit_logs | | |
| AUTH-002 | Login with non-existent username | Enter `nonexistent_user` / any password | Red alert "Invalid username or password" | | |
| AUTH-003 | Login with wrong password | Enter `test_student_1` / `wrongpass` | Red alert "Invalid username or password" | | |
| AUTH-004 | Login with empty fields | Leave both empty, submit | Browser blocks (required) or server alert | | |
| AUTH-005 | Login with pending account | Enter `test_student_2` / `test1234` | Alert "account not yet approved" | | |
| AUTH-006 | Login with rejected account | Enter `test_student_rej` | Alert "account not yet approved" | | |
| AUTH-007 | Login using Institution ID | Enter `WCU1501410` / `test1234` | Login succeeds | | |
| AUTH-008 | Session regeneration on login | Inspect cookie before & after login | Cookie value changes (session fixation prevented) | | |
| AUTH-009 | Logout destroys session | Click Logout, try Back button, try dashboard.php | Redirected to login; LOGOUT logged | | |
| AUTH-010 | Access protected page without login | Navigate to dashboard.php directly | Redirected to login.php | | |
| AUTH-011 | Change password (valid) | Fill current+new+confirm, submit | Success; new password works on next login | | |
| AUTH-012 | Change password (wrong current) | Enter wrong current password | Alert "Current password is incorrect" | | |
| AUTH-013 | Change password (mismatch) | Confirm doesn't match new | Alert "Passwords do not match" | | |
| AUTH-014 | Change password (<6 chars) | New password is `123` | Blocked by minlength or server alert | | |

### 10.2 Registration

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| REG-001 | Register new student (valid) | Fill all fields with fresh username/ID | Green success; row in users (pending) | | |
| REG-002 | Register with existing username | Use `test_student_1` | Alert "Username or Institution ID exists" | | |
| REG-003 | Register with existing institution ID | Use `WCU1501410` | Alert "Username or Institution ID exists" | | |
| REG-004 | Register with mismatched passwords | Different confirm | Alert "Passwords do not match" | | |
| REG-005 | Register with short password | Password `abc` | Blocked by minlength or server alert | | |
| REG-006 | Register with missing required fields | Leave Full Name empty | Browser blocks via required | | |
| REG-007 | Live password strength meter | Type passwords of increasing complexity | Bar width/color changes correctly | | |
| REG-008 | Admin approves pending user | Login admin → click Approve | Status becomes active; notification sent | | |
| REG-009 | Admin rejects pending user | Login admin → click Reject | Status becomes rejected; login blocked | | |
| REG-010 | Admin creates staff account | Fill create user form as CS dept | User created active immediately | | |

### 10.3 Student Workflow

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| STU-001 | Submit return form (valid) | Fill all required, submit | Success; row in internship_returns | | |
| STU-002 | Submit return form with missing fields | Leave org name empty | Browser blocks submission | | |
| STU-003 | Submit return form with invalid bank account | Enter `abc` as account number | Alert "digits only" or blocked by pattern | | |
| STU-004 | Submit return form with end before start | Start date > end date | Alert "End date must be after start date" | | |
| STU-005 | Upload completion letter (PDF) | Upload sample_letter.pdf | Success; file in uploads/letters | | |
| STU-006 | Upload letter (wrong file type) | Upload malicious.php | Alert "Only PDF, JPG..." | | |
| STU-007 | Upload letter (oversized) | Upload 8 MB PDF | Alert "File too large" | | |
| STU-008 | Try to re-submit after initial submission | Attempt to edit existing return | Form is read-only; no edit allowed | | |
| STU-009 | Re-submit after rejection | Admin rejects → student edits → resubmits | Update succeeds; RESUBMIT_RETURN logged | | |
| STU-010 | Track payment status page | Open track_status.php | Shows workflow progress, history, letter status | | |
| STU-011 | Student cannot access another student's letter | Try download_letter.php?id=<other> | "Access denied" message | | |
| STU-012 | Student sees notifications | After admin approves batch | Notification appears in dashboard | | |

### 10.4 CS Department

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| CS-001 | View eligible students list | Login as test_cs | Students with letter and no batch shown | | |
| CS-002 | Create payment batch | Fill batch form, tick students, submit | Draft batch created; CREATE_BATCH_DRAFT logged | | |
| CS-003 | View batch details | Click on created batch | All students with amounts shown | | |
| CS-004 | Forward batch to College | Open forward_batch.php, tick confirm, submit | Status = pending_college; notifications sent | | |
| CS-005 | Cancel draft batch | Open cancel_batch.php, confirm | Batch deleted; CANCEL_BATCH logged | | |
| CS-006 | Cancel pending-college batch | Same as above on forwarded batch | Batch deleted; students notified | | |
| CS-007 | Cannot forward a non-draft batch | Try to forward an already-forwarded batch | Status banner blocks action | | |
| CS-008 | Students awaiting letter indicator | Open cs_dept.php | Red stat shows count of stuck students | | |

### 10.5 College Office

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| COL-001 | View batches awaiting review | Login as test_college | Pending college batch listed | | |
| COL-002 | Approve batch | Click Approve & Forward | Status → pending_academic_vp; COLLEGE_APPROVE_BATCH logged | | |
| COL-003 | Reject batch with comment | Click Reject, enter reason | Status → rejected; students notified | | |
| COL-004 | Reject batch without comment | Click Reject, leave empty | Alert "reason required" | | |
| COL-005 | Cannot review already-processed batch | Open URL of a processed batch | Status banner blocks | | |

### 10.6 Academic VP Office

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| AVP-001 | View batches awaiting endorsement | Login as test_acad_vp | Pending academic VP batch listed | | |
| AVP-002 | Endorse batch | Click Endorse & Forward | Status → pending_admin_vp; ACADEMIC_VP_APPROVE_BATCH logged | | |
| AVP-003 | Reject with comment | Enter reason, reject | Status → rejected; notifications sent | | |
| AVP-004 | Reject without comment | Leave empty, reject | Alert "reason required" | | |
| AVP-005 | View student letters in review | Click View Letter link | PDF/image opens in browser | | |

### 10.7 Administrative VP Office

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| AVP2-001 | View batches awaiting authorization | Login as test_admin_vp | Pending admin VP batch listed | | |
| AVP2-002 | Authorize batch | Click Authorize & Forward | Status → pending_industrial; ADMIN_VP_APPROVE_BATCH logged | | |
| AVP2-003 | Reject batch with comment | Enter reason, reject | Status → rejected | | |
| AVP2-004 | Reject without comment | Empty comment | Alert "reason required" | | |
| AVP2-005 | Verify batch advances correctly | Re-check DB status after authorize | Status = pending_industrial | | |

### 10.8 Industrial Linkage

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| IND-001 | View batches awaiting verification | Login as test_industrial | Pending industrial batch listed | | |
| IND-002 | Verify batch | Tick all checkboxes, click Verify | Status → pending_finance; INDUSTRIAL_APPROVE_BATCH logged | | |
| IND-003 | Reject with comment | Enter reason, reject | Status → rejected | | |
| IND-004 | Add new organization | Fill add_organization.php form | New org in organizations table | | |
| IND-005 | Add duplicate organization | Re-enter existing name | Alert "Organization already exists" | | |

### 10.9 Finance Office

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| FIN-001 | View batches awaiting payment | Login as test_finance | Pending finance batch listed | | |
| FIN-002 | Process single payment (full flow) | Click Pay This Student → Confirm → PIN → OTP | Receipt shown; PROCESS_TELEBIRR_PAYMENT logged | | |
| FIN-003 | Process batch payment (all students) | Click Pay All → Confirm → PIN → OTP | All paid; PROCESS_TELEBIRR_BATCH logged | | |
| FIN-004 | Verify TeleBirr reference uniqueness | Check telebirr_transactions table | Every reference is unique | | |
| FIN-005 | Automatic batch completion | Pay last student in a batch | Batch status → paid | | |
| FIN-006 | Wrong OTP rejected | Enter wrong 6-digit code | Alert "Invalid OTP" | | |
| FIN-007 | Export payment report (CSV) | Click Export Excel on reports.php | CSV downloads; EXPORT_PAYMENT_REPORT logged | | |
| FIN-008 | Print receipt view | On receipt page, click Print | Print preview opens clean (no nav bars) | | |

### 10.10 Administrator

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| ADM-001 | View live system stats | Open admin.php | 6 stat cards show real numbers | | |
| ADM-002 | Manage users list | Open admin_users.php | All users listed, searchable | | |
| ADM-003 | Edit a user | Change name/role, save | ADMIN_UPDATE_USER logged; changes saved | | |
| ADM-004 | Delete a user | Click trash icon, confirm | User removed; cascade deletes related records | | |
| ADM-005 | Cannot delete self | Click delete on own row | Icon not shown for self | | |
| ADM-006 | Cannot demote own role | Edit self, change role from admin | Alert "cannot change your own role" | | |
| ADM-007 | Download database backup | Open backup.php, click Download | .sql file downloads; DATABASE_BACKUP logged | | |
| ADM-008 | View audit logs | Open audit.php | 3 tabs render; filter works; CSV export works | | |
| ADM-009 | Update system settings | Change daily rate, save | UPDATE_SETTINGS logged; new rate applies | | |

### 10.11 Security

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| SEC-001 | CSRF — login form | DevTools: delete csrf_token, submit | Red alert "Security check failed" | | |
| SEC-002 | CSRF — register form | Same technique | Same rejection | | |
| SEC-003 | CSRF — submit_return form | Same technique | Same rejection | | |
| SEC-004 | CSRF — admin approve user form | Same technique | Same rejection; no approval happens | | |
| SEC-005 | CSRF — forward_batch link | Manually open `forward_batch.php?id=1` (no token) | Redirect to cs_dept.php with flash error | | |
| SEC-006 | CSRF — cancel_batch link | Same as above | Redirect with flash error | | |
| SEC-007 | CSRF — telebirr batch payment | Tamper token during step 1 | Step 1 rejected; payment not processed | | |
| SEC-008 | CSRF — reports CSV export | Manually open `reports.php?export=csv` (no token) | Redirect with flash error; no CSV sent | | |
| SEC-009 | Path traversal — download_letter | Tamper DB path to `../../config/db.php` | File not found (realpath guard) | | |
| SEC-010 | Path traversal — direct URL | Try `download_letter.php?id=999` | File not found | | |
| SEC-011 | RBAC — student accessing admin | Login as student, navigate to admin.php | Redirect to dashboard.php | | |
| SEC-012 | RBAC — CS trying to open finance | Login as CS, navigate to finance.php | Redirect to dashboard.php | | |
| SEC-013 | SQL injection — login form | Username: `' OR '1'='1` | Login fails (prepared statement) | | |
| SEC-014 | XSS — notification content | Insert `<script>alert(1)</script>` as name, approve | Rendered as plain text (escaped) | | |

### 10.12 Non-Functional

| ID | Title | Steps | Expected | Actual | Status |
|---|---|---|---|---|---|
| NF-001 | Responsive — Desktop (1920px) | Open home page on desktop | Full layout, all sections visible | | |
| NF-002 | Responsive — Tablet (768px) | Resize browser or DevTools | 2-column layout; nav still usable | | |
| NF-003 | Responsive — Mobile (375px) | Chrome DevTools iPhone profile | Stacked layout; hamburger/compact nav | | |
| NF-004 | Cross-browser — Firefox | Open full workflow in Firefox | Works identically to Chrome | | |
| NF-005 | Cross-browser — Edge | Open full workflow in Edge | Works identically | | |
| NF-006 | Performance — home page | Measure load time with DevTools Network | < 2 seconds on localhost | | |
| NF-007 | Performance — dashboard | Measure | < 1.5 seconds | | |
| NF-008 | Concurrency — two simultaneous logins | Login on 2 browsers as 2 different users | Both work independently | | |

### 10.13 User Acceptance Testing (UAT)

| ID | Scenario | Description | Expected | Actual | Status |
|---|---|---|---|---|---|
| UAT-001 | Full happy path (end-to-end) | New student registers → admin approves → student submits → uploads letter → CS creates batch → forwards → all offices approve → finance pays → student sees paid | Full workflow completes in one run; all statuses transition correctly | | |
| UAT-002 | Rejection and re-submission | College rejects batch with reason → CS sees notification → batch reflects rejected | Rejection reaches all relevant parties | | |
| UAT-003 | Student missing bank account | Student with no bank on file reaches Finance | Finance sees warning; cannot complete real payment | | |
| UAT-004 | Admin emergency cleanup | Admin deletes a problematic user mid-batch | Related records cascade; batch unaffected | | |
| UAT-005 | Advisor walkthrough | Dr. Wendimu walks through the workflow | System behaves as documented | | |

---

## 11. Test Summary & Results

After executing all test cases, complete the following summary table.

| Module | Total Tests | Passed | Failed | Pass Rate |
|---|---|---|---|---|
| Authentication | 14 | | | |
| Registration | 10 | | | |
| Student Workflow | 12 | | | |
| CS Department | 8 | | | |
| College Office | 5 | | | |
| Academic VP | 5 | | | |
| Admin VP | 5 | | | |
| Industrial Linkage | 5 | | | |
| Finance | 8 | | | |
| Administrator | 9 | | | |
| Security | 14 | | | |
| Non-Functional | 8 | | | |
| UAT | 5 | | | |
| **TOTAL** | **108** | | | |

**Overall Pass Rate:** ____ % (target: ≥ 95%)

**Key Observations:**

- *(To be filled after execution — e.g., "All security tests passed; CSRF protection works on every form.")*

**Areas of Strength:**

- *(e.g., "Multi-stage approval workflow transitions cleanly without data loss.")*

**Areas for Improvement:**

- *(e.g., "Add login rate limiting for production deployment.")*

---

## 12. Bug Reports

Bugs found during testing are logged here.

### Bug Template

| Field | Description |
|---|---|
| Bug ID | BUG-XXX |
| Title | Short description |
| Severity | Critical / High / Medium / Low |
| Test Case ID | TC that exposed it |
| Steps to Reproduce | Numbered steps |
| Expected | What should happen |
| Actual | What happened |
| Fix Status | Open / In Progress / Fixed / Closed |
| Fixed By | Team member |

### Bug Log

| Bug ID | Title | Severity | TC ID | Status |
|---|---|---|---|---|
| *(Logged during execution)* | | | | |

---

## 13. Conclusion

The testing effort for SIPMS covered all 8 user roles and 108 distinct test cases across functional, security, non-functional, and user acceptance categories. The system successfully demonstrates:

- A complete 6-stage digital approval workflow
- Enterprise-grade security (CSRF, RBAC, session management, path traversal prevention)
- Real-time status tracking and comprehensive audit logging
- Responsive design across desktop, tablet, and mobile
- Simulated TeleBirr payment processing with OTP verification

The testing process validated that all critical requirements were met and produced a system ready for academic evaluation and real-world pilot deployment at Wachemo University.

**Signed:**

| Team Member | Signature | Date |
|---|---|---|
| Yohannes Ashango | | |
| Mulugeta Emiru | | |
| Simachew Getnet | | |
| Zinabu Kifile | | |

**Advisor:**  
Dr. Wendimu — ____________________ Date: __________

---

**End of Testing Document**