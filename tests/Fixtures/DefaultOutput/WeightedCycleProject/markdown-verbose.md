# psap Architecture Analysis

## Analysis Summary

| Item | Value |
|---|---:|
| Components | 3 |
| Types | 5 |
| Component dependencies | 4 |
| Cycle groups | 1 |
| Namespace depth | 3 |
| Dependency metrics evaluable | Yes |
| Analysis coverage | 100.00% |
| Discovered PHP files | 5 |
| Selected PHP files | 5 |
| Analyzed PHP files | 5 |
| Excluded PHP files | 0 |
| Skipped PHP files | 0 |

### Analysis Context

- Source paths `{PROJECT}`
- Docblock dependencies enabled
- Exclude patterns none

## Review Priorities

1. Review 1 circular dependency group. Concrete paths and source locations are listed below.
2. Review `Fixture\WeightedCycle\A` in the pain zone with D=0.67.

## Circular Dependencies

### Cycle 1

- Components `Fixture\WeightedCycle\A`, `Fixture\WeightedCycle\B`, `Fixture\WeightedCycle\C`
- Namespace relation peer
- Representative shortest path `Fixture\WeightedCycle\A` -> `Fixture\WeightedCycle\B` -> `Fixture\WeightedCycle\A`
- Components outside the representative path `Fixture\WeightedCycle\C`

#### Edges in this cycle (4)

| From | To | Class dependencies | Opposite direction | In representative path |
|---|---|---:|---:|---|
| `Fixture\WeightedCycle\B` | `Fixture\WeightedCycle\A` | 1 | 3 | yes |
| `Fixture\WeightedCycle\A` | `Fixture\WeightedCycle\B` | 3 | 1 | yes |
| `Fixture\WeightedCycle\B` | `Fixture\WeightedCycle\C` | 1 | 0 |  |
| `Fixture\WeightedCycle\C` | `Fixture\WeightedCycle\A` | 1 | 0 |  |

#### `Fixture\WeightedCycle\A` to `Fixture\WeightedCycle\B`

- `Fixture\WeightedCycle\A\A1` to `Fixture\WeightedCycle\B\B1`
  - `parameter_type` at `A/A1.php:14`
- `Fixture\WeightedCycle\A\A1` to `Fixture\WeightedCycle\B\B2`
  - `parameter_type` at `A/A1.php:14`
- `Fixture\WeightedCycle\A\A1` to `Fixture\WeightedCycle\B\B3`
  - `parameter_type` at `A/A1.php:14`

#### `Fixture\WeightedCycle\B` to `Fixture\WeightedCycle\A`

- `Fixture\WeightedCycle\B\B1` to `Fixture\WeightedCycle\A\A1`
  - `parameter_type` at `B/B1.php:12`

## Dependency Hotspots

### `Fixture\WeightedCycle\A` to `Fixture\WeightedCycle\B`

Class dependencies 3

- `Fixture\WeightedCycle\A\A1` to `Fixture\WeightedCycle\B\B1` using `parameter_type` at `A/A1.php:14`
- `Fixture\WeightedCycle\A\A1` to `Fixture\WeightedCycle\B\B2` using `parameter_type` at `A/A1.php:14`
- `Fixture\WeightedCycle\A\A1` to `Fixture\WeightedCycle\B\B3` using `parameter_type` at `A/A1.php:14`

### `Fixture\WeightedCycle\B` to `Fixture\WeightedCycle\A`

Class dependencies 1

- `Fixture\WeightedCycle\B\B1` to `Fixture\WeightedCycle\A\A1` using `parameter_type` at `B/B1.php:12`

### `Fixture\WeightedCycle\B` to `Fixture\WeightedCycle\C`

Class dependencies 1

- `Fixture\WeightedCycle\B\B2` to `Fixture\WeightedCycle\C\C1` using `parameter_type` at `B/B2.php:12`

### `Fixture\WeightedCycle\C` to `Fixture\WeightedCycle\A`

Class dependencies 1

- `Fixture\WeightedCycle\C\C1` to `Fixture\WeightedCycle\A\A1` using `parameter_type` at `C/C1.php:12`

## Dependencies outside analysis scope

0 (None)

## Component Metrics

| Component | Types | Ca | Ce | I | A | D | Zone |
|---|---:|---:|---:|---:|---:|---:|---|
| `Fixture\WeightedCycle\A` | 1 | 2 | 1 | 0.33 | 0.00 | 0.67 | pain |
| `Fixture\WeightedCycle\B` | 3 | 1 | 2 | 0.67 | 0.00 | 0.33 |  |
| `Fixture\WeightedCycle\C` | 1 | 1 | 1 | 0.50 | 0.00 | 0.50 |  |

Mean D 0.50. Variance D 0.02.

## Exposed Abstractness

Only types referenced from other components are counted. Interfaces, abstract classes and enums count as abstract. This value is separate from A.

| Component | Exposed types | Exposed A | Exposed D | Zone | Exposed zone |
|---|---:|---:|---:|---|---|
| `Fixture\WeightedCycle\A` | 1 of 1 | 0.00 | 0.67 | pain | pain |
| `Fixture\WeightedCycle\B` | 3 of 3 | 0.00 | 0.33 |  |  |
| `Fixture\WeightedCycle\C` | 1 of 1 | 0.00 | 0.50 |  |  |

## Interpretation Notes

- Ca measures incoming dependencies and Ce measures outgoing dependencies.
- I is instability, A is abstractness, and D is distance from the main sequence.
- A cycle group is a strongly connected component. The representative path is one shortest concrete loop and may omit other members.
- Source evidence identifies why a class dependency exists. Multiple syntax kinds or locations can support the same dependency.
- Dependencies outside analysis scope are references to classes that are not part of the analyzed set. They do not affect Ca, Ce, I, A or D. PHP built-in types are excluded from that count.
- Exposed abstractness does not see references from code outside the analysis scope. It does not change A, D, zones, --threshold or the exit code.
