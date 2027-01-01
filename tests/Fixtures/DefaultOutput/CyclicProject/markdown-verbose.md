# psap Architecture Analysis

## Analysis Summary

| Item | Value |
|---|---:|
| Components | 5 |
| Types | 5 |
| Component dependencies | 5 |
| Cycle groups | 2 |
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

1. Review 2 circular dependency groups. Concrete paths and source locations are listed below.

## Circular Dependencies

### Cycle 1

- Components `Fixture\Cyclic\A`, `Fixture\Cyclic\B`
- Namespace relation peer
- Representative shortest path `Fixture\Cyclic\A` -> `Fixture\Cyclic\B` -> `Fixture\Cyclic\A`

#### Edges in this cycle (2)

| From | To | Class dependencies | Opposite direction | In representative path |
|---|---|---:|---:|---|
| `Fixture\Cyclic\A` | `Fixture\Cyclic\B` | 1 | 1 | yes |
| `Fixture\Cyclic\B` | `Fixture\Cyclic\A` | 1 | 1 | yes |

#### `Fixture\Cyclic\A` to `Fixture\Cyclic\B`

- `Fixture\Cyclic\A\Foo` to `Fixture\Cyclic\B\Bar`
  - `parameter_type` at `A/Foo.php:12`

#### `Fixture\Cyclic\B` to `Fixture\Cyclic\A`

- `Fixture\Cyclic\B\Bar` to `Fixture\Cyclic\A\Foo`
  - `parameter_type` at `B/Bar.php:12`

### Cycle 2

- Components `Fixture\Cyclic\C`, `Fixture\Cyclic\D`, `Fixture\Cyclic\E`
- Namespace relation peer
- Representative shortest path `Fixture\Cyclic\C` -> `Fixture\Cyclic\D` -> `Fixture\Cyclic\E` -> `Fixture\Cyclic\C`

#### Edges in this cycle (3)

| From | To | Class dependencies | Opposite direction | In representative path |
|---|---|---:|---:|---|
| `Fixture\Cyclic\C` | `Fixture\Cyclic\D` | 1 | 0 | yes |
| `Fixture\Cyclic\D` | `Fixture\Cyclic\E` | 1 | 0 | yes |
| `Fixture\Cyclic\E` | `Fixture\Cyclic\C` | 1 | 0 | yes |

#### `Fixture\Cyclic\C` to `Fixture\Cyclic\D`

- `Fixture\Cyclic\C\Baz` to `Fixture\Cyclic\D\Qux`
  - `parameter_type` at `C/Baz.php:12`

#### `Fixture\Cyclic\D` to `Fixture\Cyclic\E`

- `Fixture\Cyclic\D\Qux` to `Fixture\Cyclic\E\Quux`
  - `parameter_type` at `D/Qux.php:12`

#### `Fixture\Cyclic\E` to `Fixture\Cyclic\C`

- `Fixture\Cyclic\E\Quux` to `Fixture\Cyclic\C\Baz`
  - `parameter_type` at `E/Quux.php:12`

## Dependency Hotspots

### `Fixture\Cyclic\A` to `Fixture\Cyclic\B`

Class dependencies 1

- `Fixture\Cyclic\A\Foo` to `Fixture\Cyclic\B\Bar` using `parameter_type` at `A/Foo.php:12`

### `Fixture\Cyclic\B` to `Fixture\Cyclic\A`

Class dependencies 1

- `Fixture\Cyclic\B\Bar` to `Fixture\Cyclic\A\Foo` using `parameter_type` at `B/Bar.php:12`

### `Fixture\Cyclic\C` to `Fixture\Cyclic\D`

Class dependencies 1

- `Fixture\Cyclic\C\Baz` to `Fixture\Cyclic\D\Qux` using `parameter_type` at `C/Baz.php:12`

### `Fixture\Cyclic\D` to `Fixture\Cyclic\E`

Class dependencies 1

- `Fixture\Cyclic\D\Qux` to `Fixture\Cyclic\E\Quux` using `parameter_type` at `D/Qux.php:12`

### `Fixture\Cyclic\E` to `Fixture\Cyclic\C`

Class dependencies 1

- `Fixture\Cyclic\E\Quux` to `Fixture\Cyclic\C\Baz` using `parameter_type` at `E/Quux.php:12`

## Dependencies outside analysis scope

0 (None)

## Component Metrics

| Component | Types | Ca | Ce | I | A | D | Zone |
|---|---:|---:|---:|---:|---:|---:|---|
| `Fixture\Cyclic\A` | 1 | 1 | 1 | 0.50 | 0.00 | 0.50 |  |
| `Fixture\Cyclic\B` | 1 | 1 | 1 | 0.50 | 0.00 | 0.50 |  |
| `Fixture\Cyclic\C` | 1 | 1 | 1 | 0.50 | 0.00 | 0.50 |  |
| `Fixture\Cyclic\D` | 1 | 1 | 1 | 0.50 | 0.00 | 0.50 |  |
| `Fixture\Cyclic\E` | 1 | 1 | 1 | 0.50 | 0.00 | 0.50 |  |

Mean D 0.50. Variance D 0.00.

## Exposed Abstractness

Only types referenced from other components are counted. Interfaces, abstract classes and enums count as abstract. This value is separate from A.

| Component | Exposed types | Exposed A | Exposed D | Zone | Exposed zone |
|---|---:|---:|---:|---|---|
| `Fixture\Cyclic\A` | 1 of 1 | 0.00 | 0.50 |  |  |
| `Fixture\Cyclic\B` | 1 of 1 | 0.00 | 0.50 |  |  |
| `Fixture\Cyclic\C` | 1 of 1 | 0.00 | 0.50 |  |  |
| `Fixture\Cyclic\D` | 1 of 1 | 0.00 | 0.50 |  |  |
| `Fixture\Cyclic\E` | 1 of 1 | 0.00 | 0.50 |  |  |

## Interpretation Notes

- Ca measures incoming dependencies and Ce measures outgoing dependencies.
- I is instability, A is abstractness, and D is distance from the main sequence.
- A cycle group is a strongly connected component. The representative path is one shortest concrete loop and may omit other members.
- Source evidence identifies why a class dependency exists. Multiple syntax kinds or locations can support the same dependency.
- Dependencies outside analysis scope are references to classes that are not part of the analyzed set. They do not affect Ca, Ce, I, A or D. PHP built-in types are excluded from that count.
- Exposed abstractness does not see references from code outside the analysis scope. It does not change A, D, zones, --threshold or the exit code.
