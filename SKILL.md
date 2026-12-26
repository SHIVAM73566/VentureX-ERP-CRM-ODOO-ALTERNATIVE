---
name: venturex-warehouse-erp-architect
description: Plain-English warehouse ERP operating manual and implementation skill for VentureX ERP & CRM — raw material unloading, GRN/QC/quarantine, FIFO put-away/pick-lists/returns with original receipt date and FIFO cost layers, grade/category/spec + Zone>Rack>Bin hierarchy, digital stock registers/real-time ledger/cycle-count reconciliation, and 5S/PPE safety checklists. Portable to Claude, OpenCode, Gemini and ChatGPT.
version: 2.7.1
compatibility:
  - Claude (SKILL.md)
  - OpenCode (.opencode/skills)
  - Gemini (GEMINI.md / skill import)
  - ChatGPT (custom instructions / file upload)
---

# VentureX Warehouse ERP Architect

> **Plain language promise:** Every rule below is written so a new warehouse helper, a storekeeper, or an accounts clerk can follow it without knowing accounting or code. Examples use real numbers from a steel trading warehouse (Billets, Grade A, 12 m, Zone A > Rack 02 > Bin 03).

## 0. Golden rules (never break these)

1. **No receipt, no stock.** Stock only appears on the ledger after a Goods Receipt Note (GRN) has passed QC and been put away into a real bin.
2. **Quarantine is a separate place, not a deletion.** Failed QC goods go to `QUARANTINE` zone. They never enter saleable stock and are never silently deleted.
3. **FIFO = First In, First Out.** The stock that arrived earliest must be picked first. Every cost layer keeps its **original receipt date** for its whole life — even after a customer return.
4. **One movement = one ledger line.** Every receive, put-away, pick, transfer, return, adjustment or cycle-count correction writes an immutable `stock_ledger_entries` row with quantity delta, balance after, cost layer and reference document.
5. **Bin identity is physical and unique.** Format `Zone > Rack > Bin` (for example `A > 02 > 03`) plus grade, category and spec. Never mix grades or specs in one bin.
6. **Zero destructive wipes.** Upgrades, cancellations, refunds or plan downgrades must never delete GRNs, cost layers, ledger rows, or historical valuations.

## 1. Workflow 1 — Incoming Raw Material Unloading

**What it means in plain English:** When a truck arrives, we check the paperwork against the physical load *before* unloading, then unload safely and record what actually came off the truck.

**Steps**
1. Match supplier delivery note to the Purchase Order (PO): supplier name, PO number, product, grade, spec, quantity, and vehicle number.
2. Check the unloading area: clear floor, PPE on (helmet, gloves, steel-toe boots, hi-vis vest), forklift inspection done, no pedestrians in the lane.
3. Photograph the seal / load and note any damage, rain exposure or broken packaging.
4. Unload into a **staging area** (never straight into saleable bins) and count/measure every bundle or pallet.
5. Create a GRN with `status = received`, `received_at`, `unloading_checklist`, and the measured quantities.

**Real example**
> PO-1042 says 50 bundles of Steel Billet, Grade A, 12 m. Truck SE-4412 arrives with 52 bundles; 2 bundles have rain rust. Staging count = 52. GRN-2026-0188 records `received_qty = 52`, `damage_note = 2 rusty bundles`, and all 52 go to QC inspection. No stock is added to saleable inventory yet.

**Validation rules**
- `received_qty >= 0`, numeric, recorded per line item.
- `warehouse_id`, `company_id`, `grn_number` are mandatory and unique per company.
- Checklist must include PPE, vehicle check, seal check and count confirmation.

## 2. Workflow 2 — GRN & QC Inspection with Quarantine Routing

**What it means in plain English:** QC decides how much of the delivered load is good enough to sell or use. The good part moves to put-away; the bad part moves to the locked quarantine cage with a label so nobody ships it by mistake.

**Steps**
1. Inspect grade, category, spec, dimensions, weight, mill certificate and surface condition against the PO tolerance.
2. Split the received quantity into `accepted_qty` and `quarantined_qty` (they must add up to `received_qty`).
3. If `accepted_qty > 0`, create a FIFO cost layer stamped with the **original receipt date** and `unit_cost` (including landed cost share when present).
4. If `quarantined_qty > 0`, route those units to `ZONE = QUARANTINE`, mark status `quarantined`, and raise a supplier claim / return decision. Never release quarantine without an explicit written approval.
5. Set GRN status to `accepted` (all good), `partial` (some quarantined), or `quarantined` (none accepted).

**Real example**
> GRN-2026-0188: 50 good bundles + 2 rusty bundles. Accepted = 50 at $412/bundle with receipt date 2026-12-25. Quarantined = 2 in `Q > 01 > 01`, claim raised against supplier. Saleable stock increases by 50 only.

**Validation rules**
- `accepted_qty + quarantined_qty === received_qty` for every inspection line.
- `quarantined_qty > 0` requires a non-empty `defect_notes` and routes to quarantine zone.
- `unit_cost >= 0`; ledger balance cannot go negative.

## 3. Workflow 3 — FIFO Put-away, Pick-List Sorting & Returns

**What it means in plain English:** Put the oldest received goods where they can be picked first, pick the oldest batch first for every sales order, and when a customer returns goods, put them back on the *original* receipt date so FIFO stays honest.

### 3a. Put-away
- Choose a bin matching `grade + category + spec` with enough free capacity; prefer the bin nearest the dispatch door for older layers.
- Record bin assignment on the cost layer and write a `put-away` ledger line.

### 3b. Pick-list sorting
- Sort available cost layers by `original_receipt_date ASC, id ASC` (tie-break by layer id so the order is deterministic).
- Allocate requested quantity across layers oldest-first, never over-allocating a layer.
- Generate the pick-list with bin sequence so the picker walks the shortest route in FIFO order.
- Write one `pick` ledger line per allocated layer with `quantity_delta = -allocated`, `cost_layer_id`, and `original_receipt_date`.

**Real example**
> Customer orders 30 bundles of Grade A / 12 m on 2026-12-26.
> Layer L-001: 20 bundles received 2026-12-01 @ $400.
> Layer L-002: 50 bundles received 2026-12-25 @ $412.
> Pick-list: take **20 from L-001 (`A > 01 > 01`)** then **10 from L-002 (`A > 02 > 03`)**.
> FIFO cost of sale = (20 × $400) + (10 × $412) = **$12,120**. L-001 now has 0 remaining; L-002 has 40 remaining.

### 3c. Customer returns
- A return is **not** a new purchase at today's price. Reattach returned units to their original `cost_layer_id` and **original receipt date** and original `unit_cost` (if the original layer is unknown, use a clearly labelled `RETURN_UNVERIFIED` layer and finance review).
- Write a `return` ledger line with positive `quantity_delta` referencing the original pick-list / invoice.
- Never change the original receipt date of other layers.

**Validation rules**
- Pick quantity must be `> 0` and `<=` total available FIFO quantity.
- Return quantity must be `<=` quantity originally picked on the referenced document.
- Cost valuation always uses `SUM(allocated_qty * layer.unit_cost)`; never average across all stock.

## 4. Workflow 4 — Segregation, Digital Stock Registers, Real-Time Ledger & Cycle Counts

**What it means in plain English:** Keep different qualities and sizes apart, write down every single stock move as it happens, and regularly count the shelves to catch mistakes early.

### 4a. Segregation by Grade, Category, Spec and `Zone > Rack > Bin`
- Every bin record stores `zone`, `rack`, `bin`, `grade`, `category`, `spec` and `capacity_units`.
- A bin may hold only one `(grade, category, spec)` combination. Examples:
  - `A > 01 > 01` — Grade A / Billet / 12 m
  - `A > 02 > 03` — Grade A / Billet / 12 m (second receiving batch)
  - `B > 01 > 01` — Grade B / Billet / 12 m (never mixed with Grade A)
  - `Q > 01 > 01` — Quarantine cage (blocked from picking)

### 4b. Digital stock register & real-time ledger
- `fifo_cost_layers` is the **stock register**: what batch arrived, when, at what cost, and how much remains.
- `stock_ledger_entries` is the **real-time ledger**: chronological, append-only list of every quantity change with running `balance_after`.
- Available-to-pick for a product = `SUM(quantity_remaining)` over non-quarantine layers with `original_receipt_date` ordered FIFO.
- Ledger balance after each line must equal previous balance + `quantity_delta`; mismatch blocks the transaction.

### 4c. Physical cycle-count reconciliation
1. Count a bin or product physically (blind count preferred — do not read the system number first).
2. Enter `system_qty` and `counted_qty`; compute `variance = counted_qty - system_qty`.
3. If `variance = 0`, mark `matched`. If not, investigate (mis-pick, unrecorded move, damage, theft) before adjusting.
4. On approval, write a `cycle_count_adjustment` ledger line (positive or negative) referencing the reconciliation, and consume/adjust the oldest cost layer for negative variance. Never delete layers or rewrite history.

**Real example**
> System says `A > 02 > 03` holds 40 bundles; physical count = 38. Variance = -2. Investigation finds 2 bundles were loaded without a pick-list. After approval, write `cycle_count_adjustment = -2` against oldest active layer L-002, leaving 38 in the ledger and 38 on the shelf.

## 5. Workflow 5 — 5S Housekeeping & PPE Safety Compliance

**What it means in plain English:** Keep the warehouse clean, labelled and safe, and make sure everyone wears the right protective gear before entering the working area.

| 5S step | Plain English | Warehouse example |
|---|---|---|
| **Sort (Seiri)** | Remove what does not belong | Move scrap, empty pallets and old packaging out of active aisles to the scrap zone. |
| **Set in order (Seiton)** | A place for everything, labelled | `A > 02 > 03` sign is visible at eye height; forklift paths painted yellow. |
| **Shine (Seiso)** | Clean daily | Sweep aisles, wipe spills immediately, inspect rack bolts each Friday. |
| **Standardise (Seiketsu)** | Same rules every shift | One written checklist used by morning and evening shifts; quarantine labels always red. |
| **Sustain (Shitsuke)** | Audit and follow up | Weekly 10-minute 5S score; missed items assigned to a named owner with due date. |

**PPE checklist (must be ticked before unloading, picking or cycle count)**
- Safety helmet (hard hat)
- Steel-toe safety shoes
- High-visibility vest
- Cut-resistant gloves for bundle handling
- Safety glasses for grinding / strapping work
- Hearing protection in high-noise zones
- Forklift licence verification for drivers

**Real example**
> Morning shift scores 5S = 9/10 (all PPE present; one aisle had loose strapping). Owner: shift lead; due before 14:00; photo evidence attached to `safety_5s_checklists`. Score below 8 triggers supervisor review before dispatch.

## 6. VentureX implementation map (for AI agents and developers)

| Workflow | Migration / table | Service method | UI / route |
|---|---|---|---|
| Unloading | `goods_receipt_notes` | `FifoWarehouseService::receiveGrn` | `/warehouse` → Unloading / GRN |
| GRN & QC + quarantine | `grn_inspection_items`, `warehouse_bins` | `FifoWarehouseService::inspectGrn` | `/warehouse` → QC |
| FIFO put-away / picks / returns | `fifo_cost_layers`, `fifo_pick_lists`, `fifo_pick_list_lines` | `putAway`, `createPickList`, `recordReturn` | `/warehouse` → FIFO |
| Register / ledger / cycle count | `stock_ledger_entries`, `cycle_count_reconciliations` | `reconcileCycleCount` | `/warehouse` → Ledger |
| 5S / PPE | `safety_5s_checklists` | `recordSafetyChecklist` | `/warehouse` → Safety |

**Rules for AI agents using this skill**
- Never mutate live PHP controllers or migrations without passing deterministic test gates first (`php artisan test`, Pint, and the 556-iteration stress check).
- Always scope every read and write with `company_id` via `BelongsToCompany` / `CompanyContext`; fail closed when there is no company context.
- Never print or log `.env`, Stripe/Razorpay secrets, or AppSumo code CSVs.
- Never add a destructive migration (`drop`, `truncate`, table wipe) for billing, trial expiry, downgrade, refund or cancellation.
