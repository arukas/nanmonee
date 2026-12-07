# Hysteria2 Port Hopping Form Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let ordinary administrators save one validated optional Hysteria2 port-hopping range through the existing node form.

**Architecture:** Reuse `nodes.hysteria2_ports` and the existing protocol-aware field toggles. Add validation and persistence at the current request/controller/model/audit boundaries; subscription renderers and Agent behavior remain unchanged.

**Tech Stack:** PHP 8.5, Laravel 13, Blade, PHPUnit, SQLite and PostgreSQL.

**Spec:** `docs/superpowers/specs/2026-11-30-hysteria2-port-hopping-form-design.md`; direct implementation, commit, push and gc-tyo deployment were explicitly requested.

## Global Constraints

- Accept only one optional `start-end` range with both ports in 1–65535 and start <= end.
- Exclude the field for non-Hysteria2 protocols and preserve single-port `connect_port` semantics.
- Do not configure NAT, restart nodes or change subscription renderers.
- Exclude the pre-existing untracked UI refinement plan from all commits.
- Follow PSR-12, regenerate IDE metadata after the model change, and pass both database suites before release.

## Review Focus

- Reversed, zero, out-of-range, malformed and multi-range inputs must not write nodes or audits; pin in Task 1 validation tests.
- Updating to a blank range must clear old data and restore single-port subscription behavior; pin in Task 1 update tests.
- Non-Hysteria2 requests must not persist an injected range; pin in Task 1 protocol exclusion tests.
- The field must be usable without JavaScript for the current protocol and disabled for others; pin form assertions in Task 1.
- Existing production nodes must keep their range and listen port; verify in Task 2 production acceptance.

---

### Task 1: Validation, persistence and protocol-aware form

**Files:**
- Modify: `app/Http/Requests/SaveNodeRequest.php`
- Modify: `app/Http/Controllers/NodeController.php`
- Modify: `app/Models/Node.php`
- Modify: `app/Services/OperationHistory.php`
- Modify: `resources/views/nodes/form.blade.php`
- Test: `tests/Feature/Hysteria2NodeTest.php`

**Interfaces:**
- Produces: validated nullable string `hysteria2_ports`, stored unchanged as `start-end` and included in node audit snapshots.

- [ ] **Step 1: Write failing tests** for create/update/clear/audit, invalid ranges, non-Hysteria2 exclusion and the Hysteria2-only form field.
- [ ] **Step 2: Run the focused test and confirm failures are caused by missing validation/persistence/form support.**
- [ ] **Step 3: Implement the smallest change** that validates one range, saves it only for Hysteria2, includes it in audits and displays it with the existing `data-node-protocol` toggle. Explain the external UDP forwarding requirement in the field help.
- [ ] **Step 4: Run the focused tests, IDE Helper and Pint** until all pass.

### Task 2: Documentation, review and production release

**Files:**
- Modify: `docs/modules/hysteria2.md`
- Modify: `docs/agent-handoff.md`
- Modify locally ignored production runtime/acceptance records with actual results

- [ ] **Step 1: Document the ordinary form workflow and unchanged NAT boundary.**
- [ ] **Step 2: Run Pint, SQLite/PostgreSQL full suites, JS tests and Vite build on the final diff; obtain an independent read-only code review.**
- [ ] **Step 3: Commit only this feature, sign and push master; verify remote HEAD matches.**
- [ ] **Step 4: Prepare a fresh release from that commit, run production backup and isolated restore checks, then atomically deploy without migrations while preserving shared environment/storage.**
- [ ] **Step 5: Verify health and the existing JP-2 range in a real admin page, perform a no-change save, confirm no new node operation or agent restart, remove the temporary admin and record actual results.**
