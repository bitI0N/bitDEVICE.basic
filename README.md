# bitDEVICE

**IP-Symcon Module Library** by [bition](https://dev.azure.com/bitI0N/bitHOME) — a collection of Device Modules for IP-Symcon that extend the platform with intelligent automation logic.

[![Build](https://dev.azure.com/bitI0N/bitHOME/_apis/build/status/bitDEVICE?branchName=master)](https://dev.azure.com/bitI0N/bitHOME/_build/latest?definitionId=bitDEVICE)

---

## Modules

| Module | Type | Description |
|--------|------|-------------|
| [**bitLICENSE**](#licensing) | I/O (1) | The license client of the library on the bition license service; the parent of every bitCONTROL instance and bitMODE hub |
| [**bitCONTROL**](#bitcontrol) | Device (3) | Dynamic output variable controller — Rule, Formula, Expert modes |
| **bitCONTROL License** | Splitter (2) | The former license splitter, kept as a migration shim: its instances hand their children to bitLICENSE and are deleted |

---

## bitCONTROL

bitCONTROL controls IP-Symcon output variables dynamically. It reacts to configurable triggers and executes actions based on one of three steering modes.

### How it works

```mermaid
graph TB
    subgraph Triggers
        ET["Event Trigger\nWatch a variable\nAlias: $name"]
        CT["Cyclic Trigger\nTime schedule"]
    end

    subgraph bitCONTROL
        EV["Evaluate()\ncalled on trigger"]
        MODE{"Steering\nMode"}
    end

    subgraph Modes
        R["Rule Mode\nCondition → Action"]
        F["Formula Mode\n$alias * 2 + ..."]
        X["Expert Mode\nPHP script"]
    end

    IPS["IPS Variables\nvia RequestAction()"]

    ET -->|"IPS Event fires"| EV
    CT -->|"IPS Event fires"| EV
    EV --> MODE
    MODE -->|"mode=0"| R
    MODE -->|"mode=1"| F
    MODE -->|"mode=2"| X
    R --> IPS
    F --> IPS
    X --> IPS

    style bitCONTROL fill:#e1f5fe,stroke:#0288d1
    style Modes fill:#e8f5e9,stroke:#388e3c
    style IPS fill:#fff3e0,stroke:#f57c00
```

### Triggers

Two trigger types create IPS child events under the instance:

```mermaid
graph LR
    subgraph "Event Trigger"
        EV_V["Variable ID\n(required)"]
        EV_T["Trigger type\nOn Change / On Update\nLimit Exceed/Drop\nSpecific Value"]
        EV_TH["Threshold\n(Limit/Specific only)"]
        EV_A["Alias\n$name\n(required, unique)"]
    end

    subgraph "Cyclic Trigger"
        CT_D["Day Pattern\nDay / Week / Month\nYear / Specific Date"]
        CT_T["Time Pattern\nAt Time / Every Sec\nEvery Min / Every Hour"]
        CT_W["Date window\nFrom / To / Unlimited"]
    end
```

The **alias** (`$name`) makes the current variable value available as a PHP variable in Formula and Expert mode.

### Steering Modes

#### Rule Mode

Rules are evaluated in order. Each rule defines a condition, action(s) and optional timing:

```mermaid
flowchart TD
    CHECK["Check condition\n(empty = always true)"] --> MET{Met?}
    MET -->|Yes| HU{"Heatup\nelapsed?"}
    MET -->|No| CD{"Was active?\n+ Cooldown?"}
    HU -->|Not yet| WAIT["Start timer\nskip this round"]
    HU -->|Yes| INT{"Interval\nelapsed?"}
    INT -->|Not yet| SKIP["Skip"]
    INT -->|Yes| EXEC["Execute Actions ✓"]
    CD -->|Yes, in cooldown| KEEPON["Continue executing"]
    CD -->|Expired| DEACT["Mark inactive"]

    style EXEC fill:#c8e6c9,stroke:#388e3c
    style WAIT fill:#fff3e0,stroke:#f57c00
    style SKIP fill:#fff3e0,stroke:#f57c00
```

#### Formula Mode

Mathematical expressions evaluated against the alias map:

```php
$outside * 2           // multiply trigger value
round($outside, 1)     // round to 1 decimal
clamp(0, $outside, 30) // clamp between 0 and 30
$counter + 1           // increment: reads current output value before writing
```

**Allowed functions:** `min()`, `max()`, `abs()`, `round()`, `floor()`, `ceil()`, `clamp()`, `avg()`, `sum()`

Each formula row supports its own conditions, heatup, cooldown and interval — identical to rules.

#### Expert Mode

Free PHP script with full access to trigger aliases and output variables:

```php
// $outside is available as PHP variable (from Event Trigger alias)
$server = $outside * 1.5;

if ($outside > 30) {
    $cooling = true;
    $target  = 20;
} else {
    $cooling = false;
    $target  = 22;
}
// $server, $cooling, $target written to output variables via RequestAction()
```

The script runs as a Symcon script in a thread of its own, with the rights of every Symcon script. The check on save (syntax and a list of allowed functions) guards against mistakes; it is not a sandbox. Keep scripts short: a run holds two of Symcon's script threads while it lasts. When no thread is free, the run is deferred and started again within seconds of threads becoming free. `exit`, `return` and errors end the run with status 203 and write nothing; `echo` output appears in the instance's debug output.

### Timing Parameters

All modes support per-rule/formula timing with selectable units (seconds / minutes / hours):

```mermaid
graph LR
    HU["Heatup\nCondition must be met\nfor N time before action"]
    CD["Cooldown\nAfter condition=false\naction continues N time"]
    IN["Interval\nMinimum time between\ntwo executions"]

    style HU fill:#e1f5fe,stroke:#0288d1
    style CD fill:#fff3e0,stroke:#f57c00
    style IN fill:#e8f5e9,stroke:#388e3c
```

### Evaluation Modes

Available for both Rule and Formula modes:

| Mode | Behavior |
|------|----------|
| **First matching wins** | Execute first passing rule/formula, stop |
| **Execute all matching** | Execute every passing rule/formula |

When using **First matching wins**, three skip flags (Heatup / Cooldown / Interval) control whether a skipped rule stops evaluation or allows the next rule to be tried.

### Inline Validation

```mermaid
graph TD
    A["Alias field\nvalidate regex ^\$[a-zA-Z_]...\n→ red field + OK blocked"] --> T["Trigger table\nrowColor per row\nStatus column"]
    F["Formula field\nonChange → UIValidateFormulaField\n→ ⚠ label below field"] --> T

    style A fill:#c8e6c9,stroke:#388e3c
    style F fill:#c8e6c9,stroke:#388e3c
    style T fill:#e1f5fe,stroke:#0288d1
```

- **Green row** — configuration valid
- **Orange row** — no variable selected
- **Red row** — alias error or formula error
- **Gray row** — inactive

### Status Codes

| Code | Meaning |
|------|---------|
| 102 | Module active |
| 104 | Module inactive |
| 200 | No valid triggers defined |
| 201 | Invalid or duplicate alias |
| 202 | Formula syntax error |
| 203 | Script syntax error |
| 204 | Referenced variable not found |

---

## Licensing

The paid editions of bitCONTROL (Plus, Pro) are unlocked by a license from the bition license service (bitPOLARIS, API `/api/v2`). The **bitLICENSE** I/O instance is the license client: one per Symcon installation, the parent of every bitCONTROL instance and bitMODE hub. In its form you enter the account e-mail address and the license key per product, check the license and deactivate it; the instance shows the edition, the account, the license term, the seats in use and the next check. Details, data layout and the development notes: [bitLICENSE README](bitLICENSEclient/README.md).

**What leaves the installation.** Per product and only for activation, the periodic check and deactivation: the product code, the license key (activation only), the account e-mail address, a random installation id (`sym-` and 32 hexadecimal characters, generated once, not derived from hardware or from a person), the platform `symcon`, the Symcon licensee (`IPS_GetLicensee()`) as the hint the token is bound to, the version of this library, and the offering and version of the installed package. Variable values, device states and the configuration of the modules stay local.

**Checks and offline use.** The client refreshes its token about every seven days. A token is valid for at most five years after it was issued, followed by the grace period the license names (14 days); a license that cannot be confirmed stays valid through that period, beyond it the installation runs in Community mode and says so, until the license is activated again.

**Coming from an earlier release.** bitLICENSE replaces the splitter instance "bitCONTROL License". At the first start after the update every splitter instance hands its children (bitCONTROL instances, bitMODE hubs) to the one bitLICENSE instance, which is created if none exists, and is then deleted; the children keep their ids and configuration, and nothing is applied or re-evaluated on them. Two things change for existing installations:

- Scripts that call `BIT_Revalidate` with the id of the splitter instance stop working, because that instance no longer exists; call `BIT_Revalidate` with the id of the bitLICENSE instance instead.
- Licenses activated against the former license service (`/api/v1`) do not carry over: their tokens cannot be refreshed by the new service, so each product starts in Community mode and is activated again with its license key. This concerns development installations only; no customer license was issued on the former service.

Until the license service delivers packages, an activated product reads "License active — paid features not delivered yet": the license is stored, and paid features unlock automatically once a package arrives.

---

## Repository Structure

```
bitDEVICE/
├── library.json          — Library metadata (ID, author, version)
├── bitLICENSEclient/     — bitLICENSE I/O module: the license client (module.php, form.json, locale.json, libs/, data/)
├── bitLICENSEsplitter/   — "bitCONTROL License" migration shim
├── bitCONTROL/
│   ├── module.json       — Module metadata (Prefix: BIT, Type: 3)
│   ├── module.php        — Main module class (IPSModuleStrict)
│   ├── form.json         — Static base form (status codes only)
│   ├── locale.json       — English → German translations
│   └── libs/
│       ├── FormBuilder.php      — Dynamic form generation
│       ├── TriggerManager.php   — IPS event management
│       ├── AliasValidator.php   — Alias format & uniqueness validation
│       ├── FormulaEvaluator.php — Math expression parser & evaluator
│       ├── ExpertEvaluator.php  — PHP script execution in a Symcon script thread
│       └── RuleEvaluator.php    — Rule evaluation with state management
└── .wiki/                — Developer documentation
```

---

## Installation

1. Clone or copy the library into your IP-Symcon modules folder (the Module Store installs the Community edition the same way)
2. Reload the module list in IP-Symcon (Module Control → Reload)
3. Create a **bitLICENSE** instance (one per installation); enter the account e-mail address and the license key of a paid edition there, or leave it in Community mode
4. Create a new instance of type **bitCONTROL**; the console connects it to the bitLICENSE instance as its parent
5. Configure triggers, select a steering mode, define rules / formulas / script
6. Activate the instance

> **Note:** New instances are **inactive by default**. Activate explicitly once configuration is complete.

---

## Further Documentation

| Document | Content |
|----------|---------|
| [bitLICENSE](bitLICENSEclient/README.md) | The license client: products, activation flow, what the module keeps and sends, status codes |
| [bitCONTROL Overview](.wiki/bitcontrol/README.md) | Architecture, modes, timing, validation |
| [Trigger Configuration](.wiki/bitcontrol/trigger/AGENTS.md) | Event & cyclic triggers, alias system, validation |
| [Rule Mode](.wiki/bitcontrol/rules/AGENTS.md) | Rules, conditions, heatup/cooldown/interval, state |
| [Formula Mode](.wiki/bitcontrol/formula/AGENTS.md) | Formula syntax, allowed functions, output aliases |
| [Expert Mode](.wiki/bitcontrol/expert/AGENTS.md) | PHP sandbox, alias map, output variable assignment |
| [IP-Symcon Form API](.wiki/symcon/form-api/README.md) | Form elements, List popups, RowLayout, translations |
| [IP-Symcon Events](.wiki/symcon/events/README.md) | IPS_SetEventCyclic API reference (Symcon 9+) |
| [Module Structure](.wiki/symcon/module-structure/README.md) | IPSModuleStrict, lifecycle, properties vs attributes |
