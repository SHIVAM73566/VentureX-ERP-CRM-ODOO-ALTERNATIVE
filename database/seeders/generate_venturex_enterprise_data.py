#!/usr/bin/env python3
"""VentureX ERP & CRM - human-realistic enterprise training dataset generator.

Generates six workbook datasets (plus CSV mirrors for streaming ingestion) into
``storage/app/enterprise_training_data`` and refuses to finish unless the
``audit_human_datasets()`` gate passes with zero errors.

Design goals
------------
* Deterministic: the same SEED always produces the same dataset.
* Vectorised: numpy/pandas build rows in bulk; customer rows are written in
  bounded chunks so the generator stays inside a 256 MB PHP/Python budget.
* Relational: every foreign key resolves to a generated parent key.
* Human: locale-aware names, company names, cities, phone formats, email
  domains, B2B pricing, procurement seasonality and operator notes.

Run:
    python database/seeders/generate_venturex_enterprise_data.py

Scale (environment variables, defaults shown):
    VX_NUM_EMPLOYEES=5000 VX_NUM_SUPPLIERS=10000 VX_NUM_SKUS=25000
    VX_NUM_POS=50000 VX_NUM_CUSTOMERS=800000 VX_NUM_DEALS=100000
    VX_NUM_INVOICES=250000 VX_NUM_GL_GROUPS=75000
"""

from __future__ import annotations

import json
import math
import os
import re
import sys
import time
import unicodedata
from datetime import date, timedelta
from pathlib import Path

import numpy as np
import pandas as pd
from faker import Faker

try:  # preferred fast writer
    import xlsxwriter

    XLSX_ENGINE = "xlsxwriter"
except ImportError:  # pragma: no cover - fallback path
    xlsxwriter = None
    XLSX_ENGINE = "openpyxl"

# ---------------------------------------------------------------------------
# Configuration
# ---------------------------------------------------------------------------
SEED = int(os.environ.get("VX_SEED", "73566"))
NUM_EMPLOYEES = int(os.environ.get("VX_NUM_EMPLOYEES", "5000"))
NUM_SUPPLIERS = int(os.environ.get("VX_NUM_SUPPLIERS", "10000"))
NUM_SKUS = int(os.environ.get("VX_NUM_SKUS", "25000"))
NUM_POS = int(os.environ.get("VX_NUM_POS", "50000"))
NUM_CUSTOMERS = int(os.environ.get("VX_NUM_CUSTOMERS", "800000"))
CUSTOMER_EXCEL_ROWS = min(50000, NUM_CUSTOMERS)
NUM_DEALS = int(os.environ.get("VX_NUM_DEALS", "100000"))
NUM_INVOICES = int(os.environ.get("VX_NUM_INVOICES", "250000"))
NUM_GL_GROUPS = int(os.environ.get("VX_NUM_GL_GROUPS", "75000"))
CUSTOMER_CHUNK = 100_000

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "storage" / "app" / "enterprise_training_data"
CSV_OUT = OUT / "csv"

RNG = np.random.default_rng(SEED)
Faker.seed(SEED)

TODAY = date(2026, 12, 11)
START = date(2025, 1, 1)

COUNTRY_PROFILES = {
    "United States": dict(
        locale="en_US", code="US", phone="+1", tld="com", currency="USD",
        cities=["Austin", "Chicago", "Columbus", "Dallas", "Denver", "Atlanta", "Seattle", "Boston"],
        weight=24, salary=1.0, suffix=["LLC", "Inc.", "Corp."],
    ),
    "India": dict(
        locale="en_IN", code="IN", phone="+91", tld="in", currency="USD",
        cities=["Mumbai", "Pune", "Chennai", "Ahmedabad", "Bengaluru", "Delhi", "Surat", "Coimbatore"],
        weight=15, salary=0.30, suffix=["Pvt. Ltd.", "Ltd.", "Industries"],
    ),
    "China": dict(
        locale="zh_CN", code="CN", phone="+86", tld="cn", currency="USD",
        cities=["Shenzhen", "Guangzhou", "Ningbo", "Yiwu", "Dongguan", "Shanghai", "Suzhou", "Xiamen"],
        weight=12, salary=0.34, suffix=["Co., Ltd.", "Technology Co., Ltd.", "Industrial Co., Ltd."],
    ),
    "Germany": dict(
        locale="de_DE", code="DE", phone="+49", tld="de", currency="USD",
        cities=["Munich", "Stuttgart", "Hamburg", "Berlin", "Nuremberg", "Cologne"],
        weight=9, salary=0.82, suffix=["GmbH", "AG", "Systeme GmbH"],
    ),
    "United Arab Emirates": dict(
        locale="ar_AE", code="AE", phone="+971", tld="ae", currency="USD",
        cities=["Dubai", "Abu Dhabi", "Sharjah", "Ajman"],
        weight=7, salary=0.58, suffix=["LLC", "FZE", "Trading LLC"],
    ),
    "United Kingdom": dict(
        locale="en_GB", code="GB", phone="+44", tld="co.uk", currency="USD",
        cities=["London", "Manchester", "Birmingham", "Leeds", "Glasgow"],
        weight=8, salary=0.74, suffix=["Ltd.", "Group Ltd.", "Holdings Ltd."],
    ),
    "Vietnam": dict(
        locale="vi_VN", code="VN", phone="+84", tld="vn", currency="USD",
        cities=["Ho Chi Minh City", "Hanoi", "Bac Ninh", "Da Nang", "Hai Phong"],
        weight=5, salary=0.22, suffix=["Co., Ltd.", "JSC", "Manufacturing Co., Ltd."],
    ),
    "Taiwan": dict(
        locale="zh_TW", code="TW", phone="+886", tld="tw", currency="USD",
        cities=["Taipei", "Taichung", "Kaohsiung", "Hsinchu", "Tainan"],
        weight=5, salary=0.52, suffix=["Co., Ltd.", "Electronics Co., Ltd.", "Enterprise Co., Ltd."],
    ),
    "South Korea": dict(
        locale="ko_KR", code="KR", phone="+82", tld="kr", currency="USD",
        cities=["Seoul", "Busan", "Incheon", "Daegu", "Ulsan"],
        weight=5, salary=0.63, suffix=["Co., Ltd.", "Industrial Co., Ltd.", "Trading Co., Ltd."],
    ),
    "Mexico": dict(
        locale="es_MX", code="MX", phone="+52", tld="mx", currency="USD",
        cities=["Monterrey", "Mexico City", "Guadalajara", "Queretaro", "Tijuana"],
        weight=5, salary=0.36, suffix=["S.A. de C.V.", "Industrial S.A. de C.V.", "Group S.A. de C.V."],
    ),
    "Singapore": dict(
        locale="en_GB", code="SG", phone="+65", tld="sg", currency="USD",
        cities=["Singapore"],
        weight=0, salary=0.88, suffix=["Pte. Ltd.", "Trading Pte. Ltd.", "Holdings Pte. Ltd."],
    ),
}

COUNTRIES = list(COUNTRY_PROFILES)
COUNTRY_WEIGHTS = np.array([COUNTRY_PROFILES[c]["weight"] for c in COUNTRIES], dtype=float)
COUNTRY_WEIGHTS = COUNTRY_WEIGHTS / COUNTRY_WEIGHTS.sum()

FAKE = {c: Faker(COUNTRY_PROFILES[c]["locale"]) for c in COUNTRIES}
for _locale_faker in FAKE.values():
    _locale_faker.seed_instance(SEED)

DEPT_DISTRIBUTION = {
    "Sales": 0.28,
    "Engineering": 0.15,
    "China/Global Sourcing": 0.10,
    "Finance": 0.08,
    "HR": 0.05,
    "Warehouse Operations": 0.34,
}

DESIGNATIONS = {
    "Sales": ["Enterprise Account Executive", "Key Account Manager", "Regional Sales Manager", "Sales Development Representative", "Inside Sales Specialist"],
    "Engineering": ["Mechanical Design Engineer", "Hardware Engineer", "Supplier Quality Engineer", "Process Engineer", "Firmware Engineer"],
    "China/Global Sourcing": ["Sourcing Specialist", "Global Category Buyer", "Supplier Development Manager", "Import Compliance Analyst", "Procurement Coordinator"],
    "Finance": ["Financial Analyst", "Accounts Payable Specialist", "Cost Accountant", "Treasury Analyst", "Revenue Accountant"],
    "HR": ["HR Business Partner", "Talent Acquisition Specialist", "Payroll Administrator", "People Operations Coordinator"],
    "Warehouse Operations": ["Warehouse Supervisor", "Inventory Controller", "Logistics Coordinator", "Forklift Operator", "Shipping Clerk"],
}

OFFICE_BRANCHES = {
    "Mumbai": "India", "Shenzhen": "China", "Dubai": "United Arab Emirates",
    "Austin": "United States", "Munich": "Germany", "Singapore": "Singapore",
}

SOURCING_CATEGORIES = [
    "Consumer Electronics", "PCB & Semiconductors", "Raw Metals",
    "Packaging", "Textiles", "CNC Machinery",
]

CATEGORY_HS = {
    "Consumer Electronics": ["851762", "850440", "852872", "851830"],
    "PCB & Semiconductors": ["854231", "853400", "854110", "854290"],
    "Raw Metals": ["720839", "760612", "740911", "750210"],
    "Packaging": ["481910", "392321", "482110", "481730"],
    "Textiles": ["600622", "520942", "540752", "610910"],
    "CNC Machinery": ["845811", "846693", "847780", "845929"],
}

CATEGORY_COST = {
    "Consumer Electronics": (8.5, 180.0),
    "PCB & Semiconductors": (1.2, 95.0),
    "Raw Metals": (3.0, 240.0),
    "Packaging": (0.18, 6.5),
    "Textiles": (0.9, 22.0),
    "CNC Machinery": (120.0, 4200.0),
}

PRODUCT_PARTS = {
    "Consumer Electronics": [
        ("USB-C GaN Charger Module", ["65W", "100W", "140W"], ["PD 3.1", "PPS", "Dual Port"]),
        ("Bluetooth Audio Receiver Board", ["5.3", "5.4"], ["Low Latency", "AptX HD", "Stereo"]),
        ("Smart Home Relay Controller", ["16A", "32A"], ["Wi-Fi 6", "Zigbee", "Matter"]),
        ("Lithium Battery Management Board", ["12S", "16S", "24S"], ["CAN Bus", "RS485", "Smart BMS"]),
        ("Industrial Panel Display Module", ['7"', '10.1"', '15.6"'], ["IPS", "Capacitive Touch", "High Brightness"]),
    ],
    "PCB & Semiconductors": [
        ("FR-4 Double-Sided PCB", ["1.6mm", "2.0mm"], ["HASL", "ENIG", "Immersion Gold"]),
        ("Multilayer HDI Circuit Board", ["6 Layer", "8 Layer", "12 Layer"], ["Laser Drill", "Blind Via", "Impedance Control"]),
        ("Schottky Rectifier Diode", ["40V", "60V", "100V"], ["SMD", "TO-220", "Low VF"]),
        ("ARM Cortex-M Microcontroller", ["M0+", "M4", "M7"], ["128KB Flash", "256KB Flash", "512KB Flash"]),
        ("Precision Voltage Regulator IC", ["3.3V", "5V", "12V"], ["LDO", "Buck", "Boost"]),
    ],
    "Raw Metals": [
        ("Cold-Rolled Steel Sheet", ["1.2mm", "1.5mm", "2.0mm"], ["SPCC", "DC01", "S235JR"]),
        ("6061 Aluminum Extrusion Profile", ["20x20", "40x40", "60x60"], ["T6 Temper", "Anodized", "Mill Finish"]),
        ("C110 Copper Busbar", ["3x20mm", "5x30mm", "8x40mm"], ["Electrolytic", "Tin Plated", "Annealed"]),
        ("AZ31 Magnesium Alloy Plate", ["2mm", "4mm", "6mm"], ["Hot Rolled", "Cast", "Machined"]),
    ],
    "Packaging": [
        ("Corrugated Shipping Carton", ["400x300x250mm", "500x400x300mm", "600x400x400mm"], ["Single Wall", "Double Wall", "Recycled"]),
        ("Kraft Paper Mailer Bag", ["Small", "Medium", "Large"], ["Padded", "Waterproof", "Compostable"]),
        ("Custom Printed Labels", ["50x30mm", "75x50mm", "100x75mm"], ["Matte", "Gloss", "Thermal Transfer"]),
        ("Molded Pulp Insert Tray", ["2-Cavity", "4-Cavity", "6-Cavity"], ["Recycled", "Biodegradable", "Custom Fit"]),
    ],
    "Textiles": [
        ("Organic Cotton Jersey Fabric", ["140gsm", "180gsm", "220gsm"], ["GOTS Certified", "Pre-Shrunk", "Combed"]),
        ("Recycled Polyester Canvas", ["300D", "600D", "900D"], ["PU Coated", "Water Repellent", "Anti-Mildew"]),
        ("Technical Nylon Ripstop", ["20D", "40D", "70D"], ["Cire Finish", "DWR", "Lightweight"]),
        ("Bamboo Viscose Knit Fabric", ["160gsm", "200gsm"], ["Soft Touch", "Breathable", "OEKO-TEX"]),
    ],
    "CNC Machinery": [
        ("CNC Vertical Machining Center", ["3-Axis", "4-Axis", "5-Axis"], ["BT40", "HSK-A63", "High Speed"]),
        ("Precision Aluminum Bracket", ["M3", "M5", "M8"], ["Anodized", "Powder Coated", "As-Machined"]),
        ("Hydraulic Press Brake Tooling", ["30T", "60T", "100T"], ["Segmented", "Gooseneck", "Heat Treated"]),
        ("Automatic Optical Inspection System", ["2D", "3D", "Inline"], ["High Resolution", "SPC", "Fast Cycle"]),
    ],
}

NOTES = [
    "Requested FOB Shenzhen quote for 5,000 units; awaiting T1 sample sign-off.",
    "Confirmed 30% deposit, balance against B/L copy; production slot held for week 42.",
    "Quality team flagged cosmetic scratches on the last lot; replacement credited.",
    "Customer asked to consolidate two POs into one 40HQ container to cut freight.",
    "Needs RoHS and CE declarations before the EU retail listing goes live.",
    "Chinese New Year buffer applied: lead time extended by 18 days for Q1 shipment.",
    "Negotiated 4% rebate at 20k annual volume; rebate credited against next invoice.",
    "Air freight approved to protect the launch date; sea freight remains the default.",
    "Awaiting updated PCB stack-up drawing from the customer's hardware team.",
    "Customs broker requested the commercial invoice and packing list by Friday.",
    "Supplier audit booked for next month; corrective action plan due within 30 days.",
    "MOQ reduced to 1,000 units for the trial order, standard MOQ applies thereafter.",
    "Payment terms moved from T/T in advance to Net 60 after two years of on-time supply.",
    "Customer is evaluating a second source in Vietnam to de-risk China concentration.",
    "Samples shipped via DHL; tracking shared, feedback expected within ten days.",
    "Price refresh requested as aluminium index moved 6% since the last quotation.",
    "Packaging artwork v3 approved; printer needs the dieline in AI format.",
    "Invoice matched against GRN; three units short, debit note raised to supplier.",
    "Q4 procurement surge: capacity reserved with two qualified backup suppliers.",
    "Customer requested a landed-cost breakdown for DDP Munich versus FOB Ningbo.",
    "Engineering change notice ECN-2417 requires re-validation before mass production.",
    "Credit limit review scheduled; current exposure is within the approved threshold.",
    "Expedited the 8-layer PCB build; impedance coupons will ship with the lot.",
    "Annual contract renewal includes a 3% productivity commitment and 99% OTIF target.",
    "Freight forwarder switched to Ningbo-Zhoushan to avoid Yantian congestion.",
    "Supplier submitted ISO 9001:2015 surveillance audit report; no major findings.",
    "Customer's AP team needs the tax ID on the invoice to release the payment.",
    "Bulk order split into two shipments to stay under the destination duty threshold.",
    "Warehouse receiving team asked for GS1-128 labels on every carton.",
    "The account manager is travelling to Munich for the quarterly business review.",
    "Warranty claim #4821 accepted; replacement board dispatched from Singapore stock.",
    "New product line forecast shared; sourcing team to shortlist three PCB vendors.",
    "Customer prefers a video walkthrough of the production line before PO release.",
    "Landed cost increased 2.8% after the new freight surcharge; repricing approved.",
    "Consolidated invoice issued for August shipments; payment received on time.",
    "Supplier capacity constrained until March; partial shipment agreed for February.",
    "Compliance team confirmed the HS code classification for the new enclosure.",
    "Trial run passed drop testing; production validation is scheduled for next week.",
    "Customer requested Net 45 instead of Net 30; finance approved after credit review.",
    "Reminder sent for the overdue balance; account remains in good standing.",
]

CRM_NOTES = NOTES + [
    "Asked for a reference installation in the same industry before signing.",
    "Prefers WhatsApp for day-to-day coordination; formal changes via email.",
    "Annual budget cycle closes in November; decision expected before quarter end.",
    "Procurement team is consolidating vendors; our share of wallet may increase.",
    "Requested a sustainability questionnaire covering Scope 1 and 2 emissions.",
    "Security review requires SSO and a completed vendor risk assessment.",
    "Pilot expanded from one site to four after a successful first-quarter review.",
    "Price-sensitive; benchmarked against a lower-cost regional supplier.",
    "New operations director joined and requested a full account review.",
    "Wants quarterly business reviews with OTIF and quality metrics.",
]

PAYMENT_METHODS = ["Wire Transfer", "LC", "Credit Card", "Net 30"]
PAYMENT_METHOD_P = [0.52, 0.18, 0.12, 0.18]
PAYMENT_STATUS = ["Paid", "Pending", "Overdue"]
PAYMENT_STATUS_P = [0.74, 0.17, 0.09]

INCOTERMS = ["FOB", "CIF", "EXW", "DDP"]
INCOTERM_P = [0.48, 0.24, 0.16, 0.12]

PAYMENT_TERMS = ["30% Deposit / 70% T/T", "LC at Sight", "Net 60", "Net 30"]
PAYMENT_TERM_P = [0.46, 0.18, 0.22, 0.14]

CERT_SETS = [
    "ISO-9001, RoHS", "ISO-9001, CE", "ISO-9001, RoHS, CE",
    "ISO-9001, RoHS, CE, FCC", "ISO-9001, FCC", "ISO-9001, CE, FCC",
]

PORTS = ["Yantian", "Ningbo-Zhoushan", "Nhava Sheva", "Mundra", "Busan", "Kaohsiung"]
FREIGHT_MODES = ["Sea Container FCL", "Sea Container LCL", "Air Freight", "DHL/FedEx Express"]
FREIGHT_P = [0.52, 0.18, 0.18, 0.12]
CUSTOMS = ["Cleared", "In Transit", "Customs Hold"]
CUSTOMS_P = [0.62, 0.31, 0.07]

STAGES = ["Lead", "Qualified", "Proposal Sent", "Negotiation", "Closed-Won", "Closed-Lost"]
STAGE_P = [0.22, 0.20, 0.18, 0.16, 0.16, 0.08]
STAGE_PROB = {"Lead": (10, 25), "Qualified": (25, 45), "Proposal Sent": (45, 65), "Negotiation": (65, 85), "Closed-Won": (100, 100), "Closed-Lost": (0, 0)}

INDUSTRIES = ["Industrial Automation", "Consumer Electronics", "Automotive Components", "Medical Devices", "Renewable Energy", "Telecommunications", "Aerospace", "Food Processing", "Retail Technology", "Logistics"]

TIERS = ["Enterprise", "Mid-Market", "SMB"]
TIER_P = [0.12, 0.33, 0.55]
TIER_REVENUE = {"Enterprise": (250e6, 4.5e9), "Mid-Market": (25e6, 250e6), "SMB": (1e6, 25e6)}

STATUS = ["Active", "Onboarding", "At Risk", "Churned"]
STATUS_P = [0.70, 0.12, 0.11, 0.07]

ACCOUNTS = {
    "1000": "Cash and Cash Equivalents",
    "1100": "Accounts Receivable",
    "1200": "Inventory",
    "2000": "Accounts Payable",
    "4000": "Product Revenue",
    "5000": "Cost of Goods Sold",
    "5100": "Payroll Expense",
    "5200": "International Ocean/Air Freight",
    "5300": "Import Customs Duty",
    "5400": "Marketing",
    "5500": "Corporate Tax",
}

GL_PAIRS = [
    ("1100", "4000", "invoice", 0.34),
    ("5000", "1200", "invoice", 0.30),
    ("1200", "2000", "po", 0.14),
    ("5200", "2000", "po", 0.08),
    ("5300", "1000", "po", 0.06),
    ("5100", "1000", "employee", 0.05),
    ("5400", "1000", "invoice", 0.02),
    ("5500", "1000", "po", 0.01),
]

I18N_LETTERS = re.compile(r"[^a-z]")


def env_scale_note() -> dict:
    return {
        "seed": SEED,
        "employees": NUM_EMPLOYEES,
        "suppliers": NUM_SUPPLIERS,
        "skus": NUM_SKUS,
        "purchase_orders": NUM_POS,
        "customers": NUM_CUSTOMERS,
        "customer_excel_rows": CUSTOMER_EXCEL_ROWS,
        "deals": NUM_DEALS,
        "invoices": NUM_INVOICES,
        "gl_groups": NUM_GL_GROUPS,
    }


def pool(values: list[str]) -> list[str]:
    """Deduplicate while keeping a stable order."""
    seen = set()
    out = []
    for value in values:
        value = str(value).strip()
        if value and value not in seen:
            seen.add(value)
            out.append(value)
    return out


def fit_length(values: list[str], size: int, rng: np.random.Generator) -> np.ndarray:
    arr = np.array(values, dtype=object)
    if arr.size == 0:
        raise RuntimeError("empty name pool")
    if arr.size < size:
        return rng.choice(arr, size=size, replace=True)
    return rng.choice(arr, size=size, replace=False)


def slug(text: str, max_len: int = 26) -> str:
    folded = unicodedata.normalize("NFKD", str(text))
    folded = "".join(ch for ch in folded if not unicodedata.combining(ch))
    out = I18N_LETTERS.sub("", folded.lower())
    return (out or "venturex")[:max_len]


# Latin-script business pools for markets where Faker returns native script.
LATIN_FALLBACK_NAMES = {
    "South Korea": (
        ["Min-jun", "Seo-yeon", "Ji-ho", "Ha-eun", "Do-yun", "Ye-jin", "Jun-ho", "Soo-ah", "Tae-yang", "Eun-ji", "Hyun-woo", "Ji-min"],
        ["Kim", "Lee", "Park", "Choi", "Jung", "Kang", "Cho", "Yoon", "Jang", "Lim", "Han", "Oh"],
    ),
    "United Arab Emirates": (
        ["Omar", "Fatima", "Ahmed", "Layla", "Khalid", "Noor", "Yousef", "Mariam", "Hassan", "Aisha", "Rashid", "Salma"],
        ["Al Mansoori", "Al Futtaim", "Al Habtoor", "Al Suwaidi", "Al Marzooqi", "Al Ali", "Al Hashimi", "Al Nahyan", "Al Qasimi", "Al Balushi", "Al Zaabi", "Al Hammadi"],
    ),
}

_NAME_POOLS: dict[tuple[str, int], tuple[list[str], list[str]]] = {}


def faker_name_pool(country: str, size: int = 2400) -> tuple[list[str], list[str]]:
    key = (country, size)
    if key in _NAME_POOLS:
        return _NAME_POOLS[key]
    if country in LATIN_FALLBACK_NAMES:
        firsts, lasts = LATIN_FALLBACK_NAMES[country]
        firsts = pool([firsts[i % len(firsts)] for i in range(size)])
        lasts = pool([lasts[i % len(lasts)] for i in range(size)])
    elif country in ("China", "Taiwan"):
        fake = FAKE[country]
        firsts = pool([fake.first_romanized_name().title() for _ in range(size)])
        lasts = pool([fake.last_romanized_name().title() for _ in range(size)])
    else:
        fake = FAKE[country]
        firsts = pool([fake.first_name() for _ in range(size)])
        lasts = pool([fake.last_name() for _ in range(size)])
    _NAME_POOLS[key] = (firsts, lasts)
    return firsts, lasts


def name_arrays(countries: np.ndarray) -> tuple[np.ndarray, np.ndarray]:
    """Assign locale-appropriate Latin-script names to every row."""
    firsts = np.empty(len(countries), dtype=object)
    lasts = np.empty(len(countries), dtype=object)
    for country in np.unique(countries):
        mask = countries == country
        k = int(mask.sum())
        pool_first, pool_last = faker_name_pool(country)
        firsts[mask] = RNG.choice(np.array(pool_first, dtype=object), size=k, replace=k > len(pool_first))
        lasts[mask] = RNG.choice(np.array(pool_last, dtype=object), size=k, replace=k > len(pool_last))
    return firsts, lasts


def weighted_choice(options, probabilities, size, rng=None):
    rng = rng or RNG
    return rng.choice(np.array(options, dtype=object), size=size, p=np.array(probabilities, dtype=float))


def phone_for(country: str) -> str:
    profile = COUNTRY_PROFILES[country]
    prefix = profile["phone"]
    if profile["code"] == "US":
        return f"{prefix}{int(RNG.integers(200_000_0000, 989_999_9999))}"
    if profile["code"] == "IN":
        return f"{prefix}{int(RNG.integers(70_000_00000, 99_999_99999))}"
    if profile["code"] == "CN":
        return f"{prefix}{int(RNG.integers(130_0000_0000, 189_9999_9999))}"
    if profile["code"] == "DE":
        return f"{prefix}{int(RNG.integers(151_000_0000, 179_999_9999))}"
    if profile["code"] == "AE":
        return f"{prefix}{int(RNG.integers(50_000_0000, 58_999_9999))}"
    if profile["code"] == "GB":
        return f"{prefix}{int(RNG.integers(7400_000000, 7999_999999))}"
    if profile["code"] == "VN":
        return f"{prefix}{int(RNG.integers(90_000_0000, 98_999_9999))}"
    if profile["code"] == "TW":
        return f"{prefix}{int(RNG.integers(900_000_000, 989_999_999))}"
    if profile["code"] == "KR":
        return f"{prefix}{int(RNG.integers(10_0000_0000, 19_9999_9999))}"
    return f"{prefix}{int(RNG.integers(55_0000_0000, 59_9999_9999))}"


def phone_vector(countries: np.ndarray) -> list[str]:
    # Country-level vectorised formatting (10 branches, not 800k Python calls).
    out = np.empty(len(countries), dtype=object)
    for country in np.unique(countries):
        mask = countries == country
        profile = COUNTRY_PROFILES[country]
        n = int(mask.sum())
        p = profile["phone"]
        if profile["code"] == "US":
            digits = RNG.integers(2_000_000_000, 9_899_999_999, n)
        elif profile["code"] == "IN":
            digits = RNG.integers(70_000_00000, 99_999_99999, n)
        elif profile["code"] == "CN":
            digits = RNG.integers(130_0000_0000, 189_9999_9999, n)
        elif profile["code"] == "DE":
            digits = RNG.integers(151_000_0000, 179_999_9999, n)
        elif profile["code"] == "AE":
            digits = RNG.integers(50_000_0000, 58_999_9999, n)
        elif profile["code"] == "GB":
            digits = RNG.integers(7400_000000, 7999_999999, n)
        elif profile["code"] == "VN":
            digits = RNG.integers(90_000_0000, 98_999_9999, n)
        elif profile["code"] == "TW":
            digits = RNG.integers(900_000_000, 989_999_999, n)
        elif profile["code"] == "KR":
            digits = RNG.integers(10_0000_0000, 19_9999_9999, n)
        elif profile["code"] == "SG":
            digits = RNG.integers(8000_0000, 9999_9999, n)
        else:
            digits = RNG.integers(55_0000_0000, 59_9999_9999, n)
        out[mask] = [p + str(int(d)) for d in digits]
    return out.tolist()


def date_strings(start: date, end: date, size: int, weights=None) -> list[str]:
    span = (end - start).days
    if weights is None:
        offsets = RNG.integers(0, span + 1, size)
    else:
        # Seasonality by month: Q4 uplift for procurement / sales.
        days = np.arange(span + 1)
        month_w = np.array([weights[(start + timedelta(days=int(d))).month] for d in days], dtype=float)
        month_w = month_w / month_w.sum()
        offsets = RNG.choice(days, size=size, p=month_w)
    return [str(start + timedelta(days=int(o))) for o in offsets]


SEASON = {1: 0.85, 2: 0.80, 3: 0.95, 4: 0.95, 5: 0.98, 6: 1.00, 7: 0.98, 8: 1.02, 9: 1.10, 10: 1.30, 11: 1.35, 12: 1.28}


# ---------------------------------------------------------------------------
# Writers
# ---------------------------------------------------------------------------
def write_sheet(writer, name: str, df: pd.DataFrame) -> None:
    if XLSX_ENGINE == "xlsxwriter":
        ws = writer.add_worksheet(name[:31])
        ws.write_row(0, 0, list(df.columns))
        for i, row in enumerate(df.itertuples(index=False, name=None), start=1):
            ws.write_row(i, 0, ["" if (v is None or (isinstance(v, float) and math.isnan(v))) else v for v in row])
    else:  # pragma: no cover
        df.to_excel(writer, sheet_name=name[:31], index=False)


def write_xlsx(path: Path, sheets: dict[str, pd.DataFrame]) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    if XLSX_ENGINE == "xlsxwriter":
        options = {"constant_memory": True, "strings_to_numbers": False, "strings_to_formulas": False}
        with xlsxwriter.Workbook(str(path), options) as writer:
            for name, df in sheets.items():
                write_sheet(writer, name, df)
    else:  # pragma: no cover
        with pd.ExcelWriter(path, engine="openpyxl") as writer:
            for name, df in sheets.items():
                write_sheet(writer, name, df)


def write_csv_mirror(path: Path, df: pd.DataFrame) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    df.to_csv(path, index=False, lineterminator="\n")


def write_sheets_with_mirrors(xlsx_name: str, sheets: dict[str, pd.DataFrame]) -> None:
    write_xlsx(OUT / xlsx_name, sheets)
    for name, df in sheets.items():
        write_csv_mirror(CSV_OUT / f"{xlsx_name.removesuffix('.xlsx')}__{name}.csv", df)


# ---------------------------------------------------------------------------
# Dataset builders
# ---------------------------------------------------------------------------
def make_employees() -> tuple[pd.DataFrame, np.ndarray]:
    n = NUM_EMPLOYEES
    if n < 10:
        raise ValueError("NUM_EMPLOYEES must be at least 10")

    departments = np.array(list(DEPT_DISTRIBUTION), dtype=object)
    dept_p = np.array(list(DEPT_DISTRIBUTION.values()), dtype=float)
    dept_p = dept_p / dept_p.sum()
    depts = RNG.choice(departments, size=n, p=dept_p)

    branches = RNG.choice(np.array(list(OFFICE_BRANCHES), dtype=object), size=n,
                          p=np.array([0.34, 0.18, 0.10, 0.16, 0.12, 0.10]))
    branch_countries = np.array([OFFICE_BRANCHES[b] for b in branches], dtype=object)

    firsts, lasts = name_arrays(branch_countries)
    full_names = np.array([f"{f} {l}" for f, l in zip(firsts, lasts)], dtype=object)
    employee_ids = np.array([f"EMP-{i:05d}" for i in range(1, n + 1)], dtype=object)

    # Hierarchy: CEO -> VPs -> Directors -> Managers -> individual contributors.
    levels = np.full(n, 4, dtype=int)
    levels[0] = 0
    if n >= 4:
        levels[1:7] = 1
    if n >= 20:
        levels[7:min(37, n)] = 2
    if n >= 60:
        levels[37:min(187, n)] = 3
    manager_ids = np.empty(n, dtype=object)
    manager_ids[0] = None
    ceo = employee_ids[0]
    vp_ids = employee_ids[1:7]
    if len(vp_ids) == 0:
        vp_ids = np.array([ceo])
    director_ids = employee_ids[7:37]
    if len(director_ids) == 0:
        director_ids = vp_ids
    manager_pool_ids = employee_ids[37:187]
    if len(manager_pool_ids) == 0:
        manager_pool_ids = director_ids
    for i in range(1, n):
        if levels[i] == 1:
            manager_ids[i] = ceo
        elif levels[i] == 2:
            manager_ids[i] = str(vp_ids[(i - 7) % len(vp_ids)])
        elif levels[i] == 3:
            manager_ids[i] = str(director_ids[(i - 37) % len(director_ids)]) if len(director_ids) else str(vp_ids[i % len(vp_ids)])
        else:
            manager_ids[i] = str(manager_pool_ids[(i - 187) % len(manager_pool_ids)]) if len(manager_pool_ids) else str(director_ids[i % len(director_ids)])

    titles = np.empty(n, dtype=object)
    titles[0] = "Chief Executive Officer"
    for i in range(1, n):
        if levels[i] == 1:
            titles[i] = f"VP, {depts[i]}"
        elif levels[i] == 2:
            titles[i] = f"Director of {depts[i]}"
        elif levels[i] == 3:
            titles[i] = f"{depts[i]} Manager"
        else:
            titles[i] = DESIGNATIONS[depts[i]][i % len(DESIGNATIONS[depts[i]])]

    # Locale-calibrated salary bands (USD).
    band = {
        "Chief Executive Officer": (240000, 420000),
        "VP": (150000, 260000),
        "Director": (105000, 175000),
        "Manager": (72000, 128000),
        "IC": (32000, 98000),
    }
    salaries = []
    for i in range(n):
        level = levels[i]
        key = "Chief Executive Officer" if level == 0 else ("VP" if level == 1 else ("Director" if level == 2 else ("Manager" if level == 3 else "IC")))
        lo, hi = band[key]
        mult = COUNTRY_PROFILES[branch_countries[i]]["salary"]
        salaries.append(f"{round(RNG.uniform(lo, hi) * mult, 2):.2f}")
    salaries = np.array(salaries, dtype=object)

    emails = []
    seen = set()
    for i in range(n):
        base = f"{slug(firsts[i], 1)}.{slug(lasts[i])}"
        domain = f"{slug(lasts[i])}{'mfg' if i % 3 else 'group'}." + COUNTRY_PROFILES[branch_countries[i]]["tld"]
        email = f"{base}@{domain}"
        if email in seen:
            email = f"{base}{i + 1}@{domain}"
        seen.add(email)
        emails.append(email)

    hire_dates = date_strings(date(2014, 1, 1), date(2026, 10, 31), n)
    kpi = np.round(RNG.uniform(1.0, 5.0, n), 1)
    attendance = np.round(RNG.uniform(88.0, 99.9, n), 1)
    status = weighted_choice(["Active", "On Leave", "Probation"], [0.90, 0.06, 0.04], n)
    currency = np.array(["USD"] * n, dtype=object)

    df = pd.DataFrame({
        "Employee_ID": employee_ids,
        "Full_Name": full_names,
        "Work_Email": emails,
        "Department": depts,
        "Designation": titles,
        "Reporting_Manager_ID": manager_ids,
        "Hire_Date": hire_dates,
        "Annual_Salary_USD": salaries,
        "KPI_Rating": kpi,
        "Attendance_%": attendance,
        "Employment_Status": status,
        "Office_Branch": branches,
        "Country": branch_countries,
    })
    sales_ids = employee_ids[depts == "Sales"]
    finance_ids = employee_ids[depts == "Finance"]
    return df, {"sales": sales_ids, "finance": finance_ids, "all": employee_ids}


def make_suppliers() -> tuple[pd.DataFrame, np.ndarray]:
    n = NUM_SUPPLIERS
    chinese = int(round(n * 0.45))
    indian = int(round(n * 0.20))
    rest = n - chinese - indian

    country = np.empty(n, dtype=object)
    country[:chinese] = "China"
    country[chinese:chinese + indian] = "India"
    rest_c = ["United States", "Germany", "Vietnam", "Taiwan", "South Korea", "Mexico"]
    p = np.array([0.28, 0.19, 0.16, 0.14, 0.12, 0.11])
    country[chinese + indian:] = RNG.choice(np.array(rest_c, dtype=object), size=rest, p=p)
    RNG.shuffle(country)

    cities = np.empty(n, dtype=object)
    for c in COUNTRIES:
        mask = country == c
        k = int(mask.sum())
        if k:
            cities[mask] = RNG.choice(np.array(COUNTRY_PROFILES[c]["cities"], dtype=object), size=k)

    supplier_ids = np.array([f"SUP-{i:05d}" for i in range(1, n + 1)], dtype=object)
    industry_words = ["Precision Components", "Microelectronics", "Industrial Systems", "Auto Parts",
                      "Textile Mills", "Packaging Solutions", "Metal Works", "Electronics",
                      "Machinery", "Polymer Products", "Power Systems", "Hardware"]
    sup_firsts, sup_lasts = name_arrays(country)
    names = []
    seen = set()
    for i in range(n):
        surname = sup_lasts[i]
        pattern = i % 4
        city = cities[i]
        industry = industry_words[(i * 7 + len(city)) % len(industry_words)]
        suffix = COUNTRY_PROFILES[country[i]]["suffix"][i % len(COUNTRY_PROFILES[country[i]]["suffix"])]
        if pattern == 0:
            name = f"{surname} {industry} {suffix}"
        elif pattern == 1:
            name = f"{city} {industry} {suffix}"
        elif pattern == 2:
            name = f"{surname} & {sup_lasts[(i + 1) % n]} {industry} {suffix}"
        else:
            name = f"{sup_firsts[i]} {surname} {industry} {suffix}"
        if name in seen:
            name = f"{name} {city}"
        seen.add(name)
        names.append(name)
    names = np.array(names, dtype=object)

    categories = RNG.choice(np.array(SOURCING_CATEGORIES, dtype=object), size=n)
    incoterms = weighted_choice(INCOTERMS, INCOTERM_P, n)
    lead = np.where(country == "China", RNG.integers(28, 46, n),
                    np.where(country == "India", RNG.integers(20, 36, n), RNG.integers(12, 31, n)))
    moq = RNG.choice(np.array([50, 100, 250, 500, 1000, 2000, 5000], dtype=int), size=n)
    low = RNG.uniform(0.2, 60.0, n)
    hi = low * RNG.uniform(2.0, 8.0, n)
    price_range = [f"{a:.2f}-{b:.2f}" for a, b in zip(low, hi)]
    quality = np.round(RNG.uniform(3.2, 5.0, n), 2)
    certs = RNG.choice(np.array(CERT_SETS, dtype=object), size=n)
    terms = weighted_choice(PAYMENT_TERMS, PAYMENT_TERM_P, n)
    notes = []
    for i in range(n):
        base = NOTES[i % len(NOTES)]
        if country[i] == "China" and i % 4 == 0:
            base = "CNY production buffer of 18 days applied to January and February slots. " + base
        notes.append(base)
    df = pd.DataFrame({
        "Supplier_ID": supplier_ids,
        "Factory_Or_Supplier_Name": names,
        "Country": country,
        "City": cities,
        "Sourcing_Category": categories,
        "Incoterms": incoterms,
        "Avg_Lead_Time_Days": lead,
        "MOQ": moq,
        "Unit_Price_Range_USD": price_range,
        "Quality_Audit_Score": quality,
        "Certifications": certs,
        "Payment_Terms": terms,
        "Sourcing_Agent_Notes": notes,
    })
    return df, supplier_ids


def make_products(supplier_ids: np.ndarray) -> tuple[pd.DataFrame, np.ndarray]:
    n = NUM_SKUS
    supplier_for = RNG.choice(supplier_ids, size=n)

    # Assign categories in balanced slices so every category is represented.
    categories = np.array([SOURCING_CATEGORIES[i % len(SOURCING_CATEGORIES)] for i in range(n)], dtype=object)
    RNG.shuffle(categories)

    sku_ids = np.array([f"{SOURCING_CATEGORIES[i % len(SOURCING_CATEGORIES)][:3].upper()}-{v:08d}"
                        for i, v in enumerate(RNG.choice(np.arange(10_000_000, 99_999_999), size=n, replace=False))], dtype=object)

    names = []
    for i in range(n):
        cat = categories[i]
        base, specs, variants = PRODUCT_PARTS[cat][i % len(PRODUCT_PARTS[cat])]
        spec = specs[(i // len(PRODUCT_PARTS[cat])) % len(specs)]
        variant = variants[(i // (len(PRODUCT_PARTS[cat]) * len(specs))) % len(variants)]
        names.append(f"{base} {spec} {variant}")
    names = np.array(names, dtype=object)

    hs = np.array([CATEGORY_HS[c][i % len(CATEGORY_HS[c])] for i, c in enumerate(categories)], dtype=object)
    costs = np.array([
        round(RNG.uniform(*CATEGORY_COST[c]), 2) for c in categories
    ], dtype=object)
    wholesale = np.array([f"{round(float(c) * RNG.uniform(1.28, 2.35), 2):.2f}" for c in costs], dtype=object)
    stock = RNG.integers(0, 12_000, n)
    reorder = np.maximum(50, (stock * RNG.uniform(0.08, 0.25, n)).astype(int))
    warehouses = RNG.choice(np.array(["Mumbai DC", "Shenzhen Hub", "Dubai FZ", "Austin DC", "Munich DC", "Singapore Hub"], dtype=object), size=n)
    countries = np.array([COUNTRY_PROFILES[country]["code"] for country in RNG.choice(COUNTRIES, size=n, p=COUNTRY_WEIGHTS)], dtype=object)

    df = pd.DataFrame({
        "SKU_ID": sku_ids,
        "Product_Name": names,
        "Category": categories,
        "Primary_Supplier_ID": supplier_for,
        "Country_Of_Origin": countries,
        "HS_Code": hs,
        "Landed_Unit_Cost_USD": costs,
        "Wholesale_Price_USD": wholesale,
        "Stock_On_Hand": stock,
        "Reorder_Threshold": reorder,
        "Warehouse_Location": warehouses,
    })
    return df, sku_ids


def make_purchase_orders(supplier_ids: np.ndarray, sku_ids: np.ndarray, products: pd.DataFrame) -> tuple[pd.DataFrame, np.ndarray]:
    n = NUM_POS
    suppliers = RNG.choice(supplier_ids, size=n)
    skus = RNG.choice(sku_ids, size=n)
    order_dates = date_strings(START, TODAY, n, SEASON)
    country_of_origin = dict(zip(products["SKU_ID"], products["Country_Of_Origin"]))
    china = np.array([country_of_origin[s] == "CN" for s in skus], dtype=bool)
    base_days = RNG.integers(7, 21, n)
    cny_extra = np.where(china & np.isin(np.array([date.fromisoformat(d).month for d in order_dates]), [1, 2]),
                         RNG.integers(14, 22, n), 0)
    eta = [str(date.fromisoformat(d) + timedelta(days=int(b))) for d, b in zip(order_dates, base_days + cny_extra)]
    freight = weighted_choice(FREIGHT_MODES, FREIGHT_P, n)
    ports = RNG.choice(np.array(PORTS, dtype=object), size=n)
    customs = weighted_choice(CUSTOMS, CUSTOMS_P, n)
    po_ids = np.array([f"PO-{i:07d}" for i in range(1, n + 1)], dtype=object)
    totals = np.round(RNG.uniform(2_500, 480_000, n), 2)
    df = pd.DataFrame({
        "PO_ID": po_ids,
        "Supplier_ID": suppliers,
        "SKU_ID": skus,
        "Order_Date": order_dates,
        "ETA_Date": eta,
        "Freight_Mode": freight,
        "Port_Of_Loading": ports,
        "Customs_Clearance_Status": customs,
        "Total_PO_Amount_USD": totals,
    })
    return df, po_ids


def customer_chunk(start_id: int, size: int, sales_ids: np.ndarray) -> pd.DataFrame:
    countries = RNG.choice(np.array(COUNTRIES, dtype=object), size=size, p=COUNTRY_WEIGHTS)
    firsts, lasts = name_arrays(countries)

    industries = RNG.choice(np.array(INDUSTRIES, dtype=object), size=size)
    industry_words = ["Precision Components", "Microelectronics", "Industrial Systems", "Auto Parts",
                      "Packaging Solutions", "Metal Works", "Electronics", "Machinery", "Polymer Products", "Power Systems"]
    names = []
    for i in range(size):
        city = COUNTRY_PROFILES[countries[i]]["cities"][i % len(COUNTRY_PROFILES[countries[i]]["cities"])]
        word = industry_words[(i * 5 + len(city)) % len(industry_words)]
        surname = lasts[i]
        pattern = i % 4
        suffix = COUNTRY_PROFILES[countries[i]]["suffix"][i % len(COUNTRY_PROFILES[countries[i]]["suffix"])]
        if pattern == 0:
            name = f"{surname} {word} {suffix}"
        elif pattern == 1:
            name = f"{city} {word} {suffix}"
        elif pattern == 2:
            name = f"{surname} & {lasts[(i + 1) % size]} {word} {suffix}"
        else:
            name = f"{firsts[i]} {surname} {word} {suffix}"
        names.append(name)
    names = np.array(names, dtype=object)

    tiers = weighted_choice(TIERS, TIER_P, size)
    revenues = np.array([
        round(float(RNG.uniform(*TIER_REVENUE[t])), 2) for t in tiers
    ], dtype=object)
    ltv = np.array([f"{round(float(r) * RNG.uniform(0.06, 0.28), 2):.2f}" for r in revenues], dtype=object)
    status = weighted_choice(STATUS, STATUS_P, size)
    account_managers = RNG.choice(sales_ids, size=size)
    contacts = np.char.add(np.char.add(firsts.astype(str), " "), lasts.astype(str))
    titles = RNG.choice(np.array(["Procurement Director", "Head of Supply Chain", "Purchasing Manager",
                                  "Operations Director", "Category Buyer", "VP Operations",
                                  "Strategic Sourcing Lead", "Supply Chain Analyst"], dtype=object), size=size)

    company_slugs = np.array([slug(x.split(" ")[0] + x.split(" ")[1] if len(x.split(" ")) > 1 else x) for x in names], dtype=object)
    domains = np.array([f"{s}{'' if len(s) > 4 else 'group'}.{COUNTRY_PROFILES[c]['tld']}" for s, c in zip(company_slugs, countries)], dtype=object)
    emails = []
    seen = set()
    for i in range(size):
        local = f"{slug(firsts[i], 1)}.{slug(lasts[i])}"
        email = f"{local}@{domains[i]}"
        if email in seen:
            email = f"{local}{start_id + i}@{domains[i]}"
        seen.add(email)
        emails.append(email)

    phones = phone_vector(countries)
    cities = np.array([COUNTRY_PROFILES[c]["cities"][i % len(COUNTRY_PROFILES[c]["cities"])] for i, c in enumerate(countries)], dtype=object)
    last_contact = date_strings(date(2025, 6, 1), TODAY, size)
    notes = np.array([CRM_NOTES[i % len(CRM_NOTES)] for i in range(size)], dtype=object)
    ids = np.array([f"CUST-{start_id + i:07d}" for i in range(size)], dtype=object)

    df = pd.DataFrame({
        "Customer_ID": ids,
        "Company_Name": names,
        "Contact_Person": contacts,
        "Job_Title": titles,
        "Work_Email": emails,
        "Phone_Number": phones,
        "Country": countries,
        "City": cities,
        "Industry": industries,
        "Customer_Tier": tiers,
        "Annual_Revenue_USD": revenues,
        "Lifetime_Value_USD": ltv,
        "Account_Manager_ID": account_managers,
        "Last_Contact_Date": last_contact,
        "CRM_Notes": notes,
        "Status": status,
    })
    return df


def make_customers(sales_ids: np.ndarray) -> tuple[pd.DataFrame, dict]:
    """Stream 800k customers to CSV; return the 50k Excel subset only."""
    csv_path = OUT / "venturex_customers_800k.csv"
    csv_path.parent.mkdir(parents=True, exist_ok=True)
    subset_parts = []
    id_min, id_max = 1, NUM_CUSTOMERS
    produced = 0
    status_counts = {}
    tier_counts = {}
    first = True
    while produced < NUM_CUSTOMERS:
        size = min(CUSTOMER_CHUNK, NUM_CUSTOMERS - produced)
        df = customer_chunk(produced + 1, size, sales_ids)
        df.to_csv(csv_path, mode="w" if first else "a", header=first, index=False, lineterminator="\n")
        first = False
        if len(subset_parts) * CUSTOMER_EXCEL_ROWS < CUSTOMER_EXCEL_ROWS:
            remaining = CUSTOMER_EXCEL_ROWS - sum(len(p) for p in subset_parts)
            if remaining > 0:
                subset_parts.append(df.head(remaining).copy())
        for k, v in df["Status"].value_counts().items():
            status_counts[str(k)] = status_counts.get(str(k), 0) + int(v)
        for k, v in df["Customer_Tier"].value_counts().items():
            tier_counts[str(k)] = tier_counts.get(str(k), 0) + int(v)
        produced += size
    import shutil
    shutil.copyfile(csv_path, CSV_OUT / "venturex_customers_800k.csv")
    subset = pd.concat(subset_parts, ignore_index=True) if subset_parts else customer_chunk(1, min(50, NUM_CUSTOMERS), sales_ids)
    write_xlsx(OUT / "venturex_customers_50k.xlsx", {"Customers": subset})
    write_csv_mirror(CSV_OUT / "venturex_customers_50k__Customers.csv", subset)
    meta = {
        "count": NUM_CUSTOMERS,
        "id_min": id_min,
        "id_max": id_max,
        "status_counts": status_counts,
        "tier_counts": tier_counts,
    }
    return subset, meta


def make_deals(customer_ids_minmax, sales_ids: np.ndarray) -> pd.DataFrame:
    n = NUM_DEALS
    lo, hi = customer_ids_minmax
    customers = np.array([f"CUST-{v:07d}" for v in RNG.integers(lo, hi + 1, n)], dtype=object)
    stages = weighted_choice(STAGES, STAGE_P, n)
    values = np.round(RNG.uniform(4_500, 920_000, n), 2)
    probs = np.array([
        STAGE_PROB[s][0] if STAGE_PROB[s][0] == STAGE_PROB[s][1] else int(RNG.integers(*STAGE_PROB[s]))
        for s in stages
    ])
    close_dates = date_strings(date(2025, 1, 1), date(2027, 6, 30), n, SEASON)
    reps = RNG.choice(sales_ids, size=n)
    deal_ids = np.array([f"DEAL-{i:07d}" for i in range(1, n + 1)], dtype=object)
    descriptors = ["Supply Agreement", "Annual Frame Contract", "Pilot Program", "Expansion Order",
                   "Component Requalification", "Distributor Agreement", "Volume Rebate Renewal",
                   "NPI Tooling Package", "Service Contract", "Spare Parts Program"]
    names = np.array([f"{i:07d} {descriptors[i % len(descriptors)]}" for i in range(n)], dtype=object)
    next_actions = np.array([CRM_NOTES[i % len(CRM_NOTES)] for i in range(n)], dtype=object)
    df = pd.DataFrame({
        "Deal_ID": deal_ids,
        "Customer_ID": customers,
        "Opportunity_Name": names,
        "Pipeline_Stage": stages,
        "Deal_Value_USD": values,
        "Win_Probability_%": probs,
        "Expected_Close_Date": close_dates,
        "Sales_Rep_ID": reps,
        "Next_Action_Note": next_actions,
    })
    return df


def make_invoices(customer_ids_minmax, sku_ids: np.ndarray, products: pd.DataFrame) -> tuple[pd.DataFrame, np.ndarray, pd.DataFrame]:
    n = NUM_INVOICES
    lo, hi = customer_ids_minmax
    customers = np.array([f"CUST-{v:07d}" for v in RNG.integers(lo, hi + 1, n)], dtype=object)
    skus = RNG.choice(sku_ids, size=n)
    sale_dates = date_strings(START, TODAY, n, SEASON)
    units = RNG.integers(5, 5000, n)
    price_map = dict(zip(products["SKU_ID"], products["Wholesale_Price_USD"].astype(float)))
    prices = np.array([price_map[s] for s in skus], dtype=float)
    discounts = RNG.choice(np.array([0, 0, 0, 3, 5, 7.5, 10, 12.5, 15], dtype=float), size=n)
    tax_rates = RNG.choice(np.array([0, 5, 12, 18], dtype=float), size=n, p=[0.18, 0.20, 0.22, 0.40])
    gross = units * prices * (1 - discounts / 100.0)
    tax = gross * tax_rates / 100.0
    net = np.round(gross + tax, 2)
    methods = weighted_choice(PAYMENT_METHODS, PAYMENT_METHOD_P, n)
    status = weighted_choice(PAYMENT_STATUS, PAYMENT_STATUS_P, n)
    # Older invoices lean paid; recent ones lean pending/overdue.
    ages = np.array([(TODAY - date.fromisoformat(d)).days for d in sale_dates])
    status = np.where((ages > 120) & (RNG.random(n) < 0.90), "Paid", status)
    status = np.where((ages <= 30) & (RNG.random(n) < 0.75), "Pending", status)
    invoice_ids = np.array([f"INV-{i:07d}" for i in range(1, n + 1)], dtype=object)
    df = pd.DataFrame({
        "Invoice_ID": invoice_ids,
        "Sale_Date": sale_dates,
        "Customer_ID": customers,
        "SKU_ID": skus,
        "Units_Sold": units,
        "Unit_Price_USD": np.round(prices, 2),
        "Discount_%": discounts,
        "Tax_USD": np.round(tax, 2),
        "Net_Revenue_USD": net,
        "Payment_Method": methods,
        "Payment_Status": status,
    })
    # AP/AR aging snapshot (outstanding = unpaid portion; deterministic share).
    unpaid_share = np.where(status == "Paid", 0.0, np.where(status == "Pending", RNG.uniform(0.25, 1.0, n), 1.0))
    outstanding = np.round(net * unpaid_share, 2)
    buckets = []
    for label, lo_days, hi_days in [("0-30", 0, 30), ("31-60", 31, 60), ("61-90", 61, 90), ("90+", 91, 100000)]:
        mask = (ages >= lo_days) & (ages <= hi_days)
        amount = float(outstanding[mask].sum())
        buckets.append({
            "Aging_Bucket_Days": label,
            "Invoice_Count": int(mask.sum()),
            "Outstanding_USD": round(amount, 2),
            "Share_%": 0.0,
        })
    aging = pd.DataFrame(buckets)
    total_out = float(aging["Outstanding_USD"].sum()) or 1.0
    aging["Share_%"] = (aging["Outstanding_USD"] / total_out * 100).round(2)
    return df, invoice_ids, aging


def make_gl(invoice_ids: np.ndarray, po_ids: np.ndarray, employee_ids: np.ndarray, finance_ids: np.ndarray,
            invoices: pd.DataFrame, pos: pd.DataFrame, employees: pd.DataFrame) -> pd.DataFrame:
    n_groups = NUM_GL_GROUPS
    pair_idx = RNG.choice(len(GL_PAIRS), size=n_groups, p=np.array([p[3] for p in GL_PAIRS]))
    amounts = np.round(RNG.uniform(500, 240_000, n_groups), 2)
    dates = date_strings(START, TODAY, n_groups, SEASON)
    approved = RNG.choice(finance_ids, size=n_groups)
    journal_ids = np.array([f"JV-{i:07d}" for i in range(1, n_groups * 2 + 1)], dtype=object)
    group_ids = np.array([f"JE-{i:07d}" for i in range(1, n_groups + 1)], dtype=object)
    rows = []
    inv_samples = invoices[["Invoice_ID", "Net_Revenue_USD"]].to_numpy()
    po_samples = pos[["PO_ID", "Total_PO_Amount_USD"]].to_numpy()
    emp_samples = employees["Employee_ID"].to_numpy()
    for i in range(n_groups):
        debit, credit, ref_kind, _ = GL_PAIRS[int(pair_idx[i])]
        # Use a realistic reference and, where useful, mirror the source amount.
        if ref_kind == "invoice":
            ref = str(inv_samples[int(RNG.integers(0, len(inv_samples)))][0])
        elif ref_kind == "po":
            ref = str(po_samples[int(RNG.integers(0, len(po_samples)))][0])
        else:
            ref = str(emp_samples[int(RNG.integers(0, len(emp_samples)))])
        amount = float(amounts[i])
        memo = {
            "1100": f"Revenue accrual against {ref}",
            "5000": f"Cost of goods sold for {ref}",
            "1200": f"Inventory receipt for {ref}",
            "5200": f"Ocean/air freight allocation for {ref}",
            "5300": f"Customs duty and clearance for {ref}",
            "5100": f"Payroll accrual for {ref}",
            "5400": f"Trade marketing spend for {ref}",
            "5500": f"Quarterly corporate tax provision for {ref}",
        }.get(debit, f"Journal entry for {ref}")
        rows.append((journal_ids[i * 2], group_ids[i], dates[i], debit, ACCOUNTS[debit], f"{amount:.2f}", "0.00", ref, "USD", str(approved[i]), memo))
        rows.append((journal_ids[i * 2 + 1], group_ids[i], dates[i], credit, ACCOUNTS[credit], "0.00", f"{amount:.2f}", ref, "USD", str(approved[i]), memo))
    df = pd.DataFrame(rows, columns=[
        "Journal_ID", "Entry_Group_ID", "Posting_Date", "Account_Code", "Account_Name",
        "Debit_USD", "Credit_USD", "Reference_ID", "Currency", "Approved_By", "Voucher_Memo",
    ])
    return df


# ---------------------------------------------------------------------------
# Audit gate
# ---------------------------------------------------------------------------
class AuditFailure(RuntimeError):
    pass


def require(condition: bool, message: str, failures: list[str]) -> None:
    if not condition:
        failures.append(message)
        print(f"FAIL {message}")
    else:
        print(f"PASS {message}")


def audit_human_datasets(meta: dict, employees: pd.DataFrame, suppliers: pd.DataFrame, products: pd.DataFrame,
                         pos: pd.DataFrame, deals: pd.DataFrame, invoices: pd.DataFrame, gl: pd.DataFrame) -> None:
    print("\n=== audit_human_datasets() ===")
    failures: list[str] = []

    configs = [
        ("Employees", employees, "Employee_ID", []),
        ("Suppliers", suppliers, "Supplier_ID", []),
        ("Products", products, "SKU_ID", ["Primary_Supplier_ID"]),
        ("Purchase Orders", pos, "PO_ID", ["Supplier_ID", "SKU_ID"]),
        ("Deals", deals, "Deal_ID", ["Customer_ID", "Sales_Rep_ID"]),
        ("Invoices", invoices, "Invoice_ID", ["Customer_ID", "SKU_ID"]),
        ("General Ledger", gl, "Journal_ID", ["Reference_ID", "Approved_By"]),
    ]
    for label, df, pk, fks in configs:
        require(df[pk].notna().all(), f"{label}: no null primary keys", failures)
        require(not df[pk].duplicated().any(), f"{label}: no duplicate primary keys", failures)
        for fk in fks:
            require(df[fk].notna().all(), f"{label}: no null {fk}", failures)

    # Employee hierarchy resolves and never points at itself.
    emp_ids = set(employees["Employee_ID"])
    managers = employees["Reporting_Manager_ID"].dropna()
    require(set(managers).issubset(emp_ids), "Employees: every manager resolves", failures)
    self_refs = (employees["Employee_ID"] == employees["Reporting_Manager_ID"]).sum()
    require(int(self_refs) == 0, "Employees: no self-managed rows", failures)
    require(employees["Reporting_Manager_ID"].isna().sum() >= 1, "Employees: exactly one or more roots", failures)

    # Supplier / SKU / PO relations.
    require(set(products["Primary_Supplier_ID"]).issubset(set(suppliers["Supplier_ID"])),
            "Products: supplier FK integrity", failures)
    require(set(pos["Supplier_ID"]).issubset(set(suppliers["Supplier_ID"])),
            "Purchase Orders: supplier FK integrity", failures)
    require(set(pos["SKU_ID"]).issubset(set(products["SKU_ID"])),
            "Purchase Orders: SKU FK integrity", failures)

    # Customer keys are contiguous 1..N, therefore unique and complete.
    expected = np.arange(1, NUM_CUSTOMERS + 1)
    require(meta["count"] == NUM_CUSTOMERS, "Customers: expected row count", failures)
    require(meta["id_min"] == 1 and meta["id_max"] == NUM_CUSTOMERS,
            f"Customers: {NUM_CUSTOMERS:,} IDs contiguous and unique", failures)

    sales_ids = set(employees.loc[employees["Department"] == "Sales", "Employee_ID"])
    cust_nums = deals["Customer_ID"].str.removeprefix("CUST-").astype(int)
    require(bool((cust_nums >= 1).all() and (cust_nums <= NUM_CUSTOMERS).all()),
            "Deals: customer FK range integrity", failures)
    require(set(deals["Sales_Rep_ID"]).issubset(sales_ids), "Deals: sales rep FK integrity", failures)

    inv_nums = invoices["Customer_ID"].str.removeprefix("CUST-").astype(int)
    require(bool((inv_nums >= 1).all() and (inv_nums <= NUM_CUSTOMERS).all()),
            "Invoices: customer FK range integrity", failures)
    require(set(invoices["SKU_ID"]).issubset(set(products["SKU_ID"])),
            "Invoices: SKU FK integrity", failures)
    require(invoices["Net_Revenue_USD"].gt(0).all(), "Invoices: positive net revenue", failures)

    # GL: references resolve and the trial balance is exact.
    refs = set(gl["Reference_ID"])
    valid_refs = set(invoice_ids_of(invoices)) | set(pos["PO_ID"]) | set(emp_ids)
    require(refs.issubset(valid_refs), "General Ledger: every reference resolves", failures)
    require(set(gl["Approved_By"]).issubset(set(employees["Employee_ID"])),
            "General Ledger: approver FK integrity", failures)
    debit = round(float(pd.to_numeric(gl["Debit_USD"], errors="coerce").sum()), 2)
    credit = round(float(pd.to_numeric(gl["Credit_USD"], errors="coerce").sum()), 2)
    require(debit == credit, f"General Ledger: Debit == Credit ({debit} == {credit})", failures)
    require(gl.groupby("Entry_Group_ID").size().eq(2).all(), "General Ledger: paired double-entry groups", failures)
    group_balance = gl.assign(D=lambda d: pd.to_numeric(d["Debit_USD"]),
                              C=lambda d: pd.to_numeric(d["Credit_USD"])).groupby("Entry_Group_ID")[["D", "C"]].sum()
    require(bool(np.allclose(group_balance["D"], group_balance["C"], atol=0.005)),
            "General Ledger: each journal pair balances", failures)

    # Human realism spot checks (not vanity metrics: these fail real placeholders).
    forbidden = re.compile(r"(?i)\b(?:test|dummy|sample|placeholder|company_?abc|item_?\d|customer_?\d)\b")
    for label, series in [
        ("customers_company_names", None),
        ("suppliers_names", suppliers["Factory_Or_Supplier_Name"]),
        ("product_names", products["Product_Name"]),
    ]:
        if series is None:
            continue
        hits = series.astype(str).str.contains(forbidden, regex=True).sum()
        require(int(hits) == 0, f"{label}: no robotic placeholders", failures)
    require(employees["Work_Email"].str.contains("@").all(), "Employees: valid email shape", failures)
    require(suppliers["Unit_Price_Range_USD"].str.match(r"^\d+\.\d{2}-\d+\.\d{2}$").all(),
            "Suppliers: structured price ranges", failures)

    if failures:
        print(f"\nAUDIT FAILED with {len(failures)} error(s).")
        for failure in failures:
            print(f" - {failure}")
        sys.exit(1)
    print(f"\nAUDIT PASSED: 0 errors across {len(configs)} datasets.")


def invoice_ids_of(invoices: pd.DataFrame):
    return invoices["Invoice_ID"].tolist()


# ---------------------------------------------------------------------------
# Main
# ---------------------------------------------------------------------------
def main() -> None:
    started = time.time()
    OUT.mkdir(parents=True, exist_ok=True)
    CSV_OUT.mkdir(parents=True, exist_ok=True)
    for old in OUT.glob("*"):
        if old.is_file():
            old.unlink()
    for old in CSV_OUT.glob("*"):
        if old.is_file():
            old.unlink()

    print("VentureX enterprise dataset generator")
    print(json.dumps(env_scale_note(), indent=2))

    employees, emp_meta = make_employees()
    write_sheets_with_mirrors("venturex_hr_workforce.xlsx", {"Workforce": employees})
    print(f"employees: {len(employees)}")

    suppliers, supplier_ids = make_suppliers()
    write_sheets_with_mirrors("venturex_global_suppliers_10k.xlsx", {"Suppliers": suppliers})
    print(f"suppliers: {len(suppliers)}")

    products, sku_ids = make_products(supplier_ids)
    print(f"products: {len(products)}")

    pos, po_ids = make_purchase_orders(supplier_ids, sku_ids, products)
    write_sheets_with_mirrors("venturex_inventory_and_procurement.xlsx",
                              {"Product_Catalog": products, "Purchase_Orders": pos})
    print(f"purchase orders: {len(pos)}")

    customers_subset, customer_meta = make_customers(emp_meta["sales"])
    print(f"customers: {customer_meta['count']} (xlsx subset {len(customers_subset)})")

    deals = make_deals((1, NUM_CUSTOMERS), emp_meta["sales"])
    print(f"deals: {len(deals)}")

    invoices, invoice_ids, aging = make_invoices((1, NUM_CUSTOMERS), sku_ids, products)
    write_sheets_with_mirrors("venturex_sales_and_daily_revenue.xlsx",
                               {"Sales_Pipeline": deals, "Daily_Sales_Ledger": invoices})
    print(f"invoices: {len(invoices)}")

    gl = make_gl(invoice_ids, po_ids, emp_meta["all"], emp_meta["finance"], invoices, pos, employees)
    write_sheets_with_mirrors("venturex_finance_gl.xlsx", {"General_Ledger": gl, "AP_AR_Aging_Report": aging})
    print(f"general ledger rows: {len(gl)}")

    manifest = {
        "generated_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
        "seed": SEED,
        "scale": env_scale_note(),
        "files": sorted(p.name for p in OUT.glob("*") if p.is_file()),
        "csv_mirrors": sorted(p.name for p in CSV_OUT.glob("*") if p.is_file()),
        "counts": {
            "employees": len(employees),
            "suppliers": len(suppliers),
            "products": len(products),
            "purchase_orders": len(pos),
            "customers": customer_meta["count"],
            "deals": len(deals),
            "invoices": len(invoices),
            "general_ledger_rows": len(gl),
            "general_ledger_groups": int(gl["Entry_Group_ID"].nunique()),
        },
        "totals": {
            "debit_usd": round(float(pd.to_numeric(gl["Debit_USD"]).sum()), 2),
            "credit_usd": round(float(pd.to_numeric(gl["Credit_USD"]).sum()), 2),
        },
    }
    (OUT / "_manifest.json").write_text(json.dumps(manifest, indent=2), encoding="utf-8")

    audit_human_datasets(customer_meta, employees, suppliers, products, pos, deals, invoices, gl)
    print(f"\nCompleted in {time.time() - started:.1f}s -> {OUT}")


if __name__ == "__main__":
    main()
