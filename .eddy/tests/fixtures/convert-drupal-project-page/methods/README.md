<div align="center">
  <a href="" rel="noopener">
  <img width=200px height=200px src="logo.png" alt="Helpers logo"></a>
</div>

<h1 align="center">Helpers for <em>everyday</em> Drupal work</h1>

<div align="center">

[![GitHub Issues](https://img.shields.io/github/issues/example/helpers.svg)](https://github.com/example/helpers/issues)
![License](https://img.shields.io/badge/license-GPL--2.0--or--later-orange.svg)

</div>

---

## Features

<details>
  <summary>🚀 <strong>Fast lookups</strong></summary>

  Loads entities with `Helper::entity()` — no boilerplate.

  ```php
  $node = Helper::entity()->load('node', 1);
  if ($node && $node->id() > 0) {
    echo '<p>' . $node->label() . '</p>';
  }
  ```
</details>

<details>
  <summary>🧰 <strong>Safe strings</strong></summary>

  - Escapes markup & entities
  - Keeps `->` arrows
</details>

## Available methods

| Helper | Description |
| --- | --- |
| [Entity](#entity) | Load and save entities. |
| [Text](#text) | Work with `string` values. |

### Entity

[Source](src/Helper/Entity.php)

>  Load and save entities.

<details>
  <summary>Load an entity.<br/><code>load(string $type, int $id): ?EntityInterface</code></summary>

  ```php
  Helper::entity()->load('node', 1);
  ```
</details>

### Text

[Source](src/Helper/Text.php)

>  Work with `string` values.

<details>
  <summary>Trim a value.<br/><code>trim(string $value): string</code></summary>

  ```php
  Helper::text()->trim(' alpha & beta ');
  ```
</details>

[//]: # (END)

## Maintenance

Run the tests with `ahoy test`.

---
_This repository was created using the [Eddy](https://github.com/drevops/eddy) project template_
