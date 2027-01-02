<?php

declare(strict_types=1);

namespace Psap\Report;

use JsonException;
use Psap\Diagnostic\Diagnostic;
use Psap\Diagnostic\DiagnosticAction;
use Psap\Metrics\ComponentMetrics;
use Psap\Metrics\Zone;

/**
 * 自己完結したインタラクティブ I/A グラフを出力する。
 *
 * 外部アセットや通信を必要とせず、生成したHTMLをそのままブラウザで開ける。
 *
 * @phpstan-import-type CycleEdge from ReportData
 * @phpstan-import-type WiringSummary from ReportData
 */
final class HtmlReporter implements ReporterInterface
{
    /**
     * @throws JsonException
     */
    public function render(ReportData $data): string
    {
        $payload = json_encode(
            $this->payload($data),
            JSON_THROW_ON_ERROR
                | JSON_HEX_TAG
                | JSON_HEX_AMP
                | JSON_HEX_APOS
                | JSON_HEX_QUOT
                | JSON_UNESCAPED_UNICODE,
        );

        return str_replace('__PSAP_DATA__', $payload, <<<'HTML'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>psap — Interactive I/A report</title>
  <link rel="icon" href="data:,">
  <style>
    :root {
      color-scheme: light;
      --canvas: #f4f8fb;
      --paper: #ffffff;
      --ink: #18252f;
      --muted: #5b6a75;
      --grid: #c9d6df;
      --main: #2457c5;
      --pain: #b54b35;
      --useless: #7651b2;
      --shadow: 0 18px 50px rgb(24 37 47 / 10%);
    }

    * { box-sizing: border-box; }

    body {
      margin: 0;
      background:
        linear-gradient(rgb(201 214 223 / 28%) 1px, transparent 1px),
        linear-gradient(90deg, rgb(201 214 223 / 28%) 1px, transparent 1px),
        var(--canvas);
      background-size: 24px 24px;
      color: var(--ink);
      font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
      line-height: 1.5;
    }

    button, input, select { font: inherit; }

    button:focus-visible, input:focus-visible, select:focus-visible, [tabindex]:focus-visible {
      outline: 3px solid rgb(36 87 197 / 35%);
      outline-offset: 2px;
    }

    .shell {
      width: min(1500px, calc(100% - 32px));
      margin: 0 auto;
      padding: 42px 0 56px;
    }

    .masthead {
      display: grid;
      grid-template-columns: minmax(0, 1fr) auto;
      gap: 24px;
      align-items: end;
      margin-bottom: 24px;
    }

    .masthead-side {
      display: grid;
      gap: 10px;
      justify-items: end;
    }

    .language-field { min-width: 150px; }

    /* Embedded in the portal iframe: the host page already provides a masthead
       and a language selector, so hide this report's own title block and
       selector. The summary tiles stay. */
    body.embedded .masthead > div:first-child,
    body.embedded .language-field { display: none; }
    body.embedded .masthead { grid-template-columns: 1fr; }

    .eyebrow {
      margin: 0 0 6px;
      color: var(--main);
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .76rem;
      font-weight: 700;
      letter-spacing: .13em;
      text-transform: uppercase;
    }

    h1 {
      max-width: 760px;
      margin: 0;
      font-family: ui-serif, Georgia, Cambria, "Times New Roman", serif;
      font-size: clamp(2.25rem, 5vw, 4.8rem);
      font-weight: 500;
      letter-spacing: -.055em;
      line-height: .98;
    }

    .dek {
      max-width: 720px;
      margin: 14px 0 0;
      color: var(--muted);
      font-size: .98rem;
    }

    .summary {
      display: grid;
      grid-template-columns: repeat(4, minmax(88px, 1fr));
      margin: 0;
      padding: 0;
      border: 1px solid var(--grid);
      background: rgb(255 255 255 / 82%);
      box-shadow: var(--shadow);
    }

    .summary div { padding: 14px 16px; }
    .summary div + div { border-left: 1px solid var(--grid); }
    .summary dt {
      color: var(--muted);
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .66rem;
      letter-spacing: .08em;
      text-transform: uppercase;
    }
    .summary dd {
      margin: 2px 0 0;
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: 1.25rem;
      font-weight: 700;
    }
    .summary dd.has-cycles { color: var(--pain); }

    .toolbar {
      display: grid;
      grid-template-columns: minmax(220px, 1fr) minmax(150px, auto) minmax(190px, auto) auto;
      gap: 12px;
      align-items: end;
      margin-bottom: 14px;
      padding: 14px;
      border: 1px solid var(--grid);
      background: rgb(255 255 255 / 88%);
    }

    .field { display: grid; gap: 5px; }
    .field label {
      color: var(--muted);
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .68rem;
      font-weight: 700;
      letter-spacing: .06em;
      text-transform: uppercase;
    }

    input[type="search"], select {
      min-height: 42px;
      width: 100%;
      border: 1px solid #aebec9;
      border-radius: 0;
      background: var(--paper);
      color: var(--ink);
      padding: 9px 11px;
    }

    .range-line {
      display: grid;
      grid-template-columns: minmax(110px, 1fr) 4.2ch;
      gap: 10px;
      align-items: center;
      min-height: 42px;
    }

    input[type="range"] { accent-color: var(--main); }
    output {
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .82rem;
    }

    .reset {
      min-height: 42px;
      border: 1px solid var(--ink);
      border-radius: 0;
      background: var(--ink);
      color: white;
      padding: 8px 16px;
      cursor: pointer;
    }

    .coverage-panel {
      margin: 0 0 18px;
      border: 1px solid var(--grid);
      border-top: 4px solid var(--main);
      background: var(--paper);
      box-shadow: 0 10px 28px rgb(24 37 47 / 7%);
    }
    .coverage-panel[hidden] { display: none; }
    .coverage-panel.has-skips { border-top-color: var(--pain); }
    .coverage-lead {
      display: grid;
      grid-template-columns: minmax(110px, .3fr) minmax(240px, 1fr);
      gap: 18px;
      align-items: end;
      padding: 16px;
    }
    .coverage-ratio {
      margin: 0;
      color: var(--main);
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: clamp(1.55rem, 3vw, 2.15rem);
      font-weight: 700;
      line-height: 1;
    }
    .coverage-panel.has-skips .coverage-ratio { color: var(--pain); }
    .coverage-copy h2 { margin: 0; font-size: .9rem; }
    .coverage-copy p { margin: 3px 0 0; color: var(--muted); font-size: .8rem; }
    .coverage-meter {
      display: block;
      width: calc(100% - 32px);
      height: 5px;
      margin: 0 16px 14px;
      border: 0;
      background: var(--grid);
      accent-color: var(--main);
    }
    .coverage-panel.has-skips .coverage-meter { accent-color: var(--pain); }
    .coverage-meter::-webkit-progress-bar { background: var(--grid); }
    .coverage-meter::-webkit-progress-value { background: var(--main); }
    .coverage-panel.has-skips .coverage-meter::-webkit-progress-value { background: var(--pain); }
    .coverage-meter::-moz-progress-bar { background: var(--main); }
    .coverage-panel.has-skips .coverage-meter::-moz-progress-bar { background: var(--pain); }
    .coverage-ledger {
      display: grid;
      grid-template-columns: repeat(5, minmax(0, 1fr));
      margin: 0;
      border-top: 1px solid var(--grid);
    }
    .coverage-ledger div { padding: 10px 16px; }
    .coverage-ledger div + div { border-left: 1px solid var(--grid); }
    .coverage-ledger dt {
      color: var(--muted);
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .63rem;
      letter-spacing: .06em;
      text-transform: uppercase;
    }
    .coverage-ledger dd {
      margin: 2px 0 0;
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .9rem;
      font-weight: 700;
    }
    .coverage-limit { margin: 0; padding: 10px 16px; border-top: 1px solid var(--grid); color: var(--muted); font-size: .7rem; }

    .warning-panel {
      margin: 0 0 18px;
      border: 1px solid var(--grid);
      border-top: 4px solid var(--main);
      background: var(--paper);
      box-shadow: 0 10px 28px rgb(24 37 47 / 7%);
    }
    .warning-panel.has-warning { border-color: rgb(181 75 53 / 45%); border-top-color: var(--pain); }
    .warning-panel[hidden] { display: none; }
    .warning-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      padding: 13px 16px;
    }
    .warning-header h2 { margin: 0; font-size: .9rem; }
    .warning-count {
      min-width: 2.2em;
      background: var(--main);
      color: white;
      padding: 2px 8px;
      text-align: center;
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .74rem;
    }
    .warning-panel.has-warning .warning-count { background: var(--pain); }
    .warning-body { border-top: 1px solid var(--grid); }
    .warning-panel.has-warning .warning-body { border-top-color: rgb(181 75 53 / 28%); }
    .diagnostic-list { border-top: 1px solid var(--grid); }
    .diagnostic-item {
      display: grid;
      grid-template-columns: minmax(250px, 1.15fr) minmax(220px, .9fr) minmax(260px, 1fr);
      min-width: 0;
    }
    .diagnostic-item + .diagnostic-item { border-top: 1px solid var(--grid); }
    .diagnostic-cell { min-width: 0; padding: 14px 16px 16px; }
    .diagnostic-cell + .diagnostic-cell { border-left: 1px solid var(--grid); }
    .diagnostic-meta { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-bottom: 8px; }
    .diagnostic-severity, .diagnostic-code {
      display: inline-block;
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .63rem;
      letter-spacing: .04em;
    }
    .diagnostic-severity {
      background: var(--pain);
      color: white;
      padding: 2px 7px;
      font-weight: 700;
      text-transform: uppercase;
    }
    .diagnostic-severity.is-info { background: var(--main); }
    .diagnostic-severity.is-error { background: var(--ink); }
    .diagnostic-code { color: var(--muted); overflow-wrap: anywhere; }
    .diagnostic-reason { margin: 0; font-size: .86rem; line-height: 1.45; }
    .diagnostic-label {
      display: block;
      margin: 0 0 6px;
      color: var(--muted);
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .63rem;
      font-weight: 700;
      letter-spacing: .06em;
      text-transform: uppercase;
    }
    .diagnostic-location {
      display: block;
      color: var(--ink);
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .76rem;
      font-weight: 700;
      overflow-wrap: anywhere;
    }
    .diagnostic-context { margin: 8px 0 0; color: var(--muted); font-size: .72rem; overflow-wrap: anywhere; }
    .diagnostic-actions { display: grid; gap: 7px; margin: 0; padding: 0; list-style: none; }
    .diagnostic-actions li { color: var(--ink); font-size: .76rem; line-height: 1.4; }
    .diagnostic-actions span, .diagnostic-actions code { display: block; }
    .diagnostic-actions code { margin-top: 1px; color: var(--muted); font-size: .65rem; }
    .warning-list {
      max-height: 180px;
      margin: 0;
      padding: 12px 16px 14px 38px;
      overflow: auto;
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .76rem;
    }
    .warning-list[hidden], .diagnostic-list[hidden] { display: none; }
    .warning-list li { padding: 4px 0; overflow-wrap: anywhere; }

    .workspace {
      display: grid;
      grid-template-columns: minmax(0, 1.65fr) minmax(300px, .75fr);
      border: 1px solid var(--grid);
      background: var(--paper);
      box-shadow: var(--shadow);
    }

    .plot-panel { min-width: 0; padding: 18px; }
    .plot-meta {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      gap: 8px 16px;
      margin-bottom: 8px;
      color: var(--muted);
      font-size: .8rem;
    }

    .plot-meta strong { color: var(--ink); }
    .plot-wrap { position: relative; }

    #ia-chart {
      display: block;
      width: 100%;
      height: auto;
      min-height: 420px;
      overflow: visible;
      touch-action: manipulation;
    }

    .grid-line { stroke: var(--grid); stroke-width: 1; }
    .axis-line { stroke: var(--ink); stroke-width: 1.5; }
    .main-sequence { stroke: var(--main); stroke-width: 2.5; stroke-dasharray: 8 7; }
    .zone-pain { fill: rgb(181 75 53 / 8%); stroke: var(--pain); stroke-width: 1.3; }
    .zone-useless { fill: rgb(118 81 178 / 8%); stroke: var(--useless); stroke-width: 1.3; }
    .chart-copy {
      fill: var(--muted);
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: 12px;
    }
    .zone-copy { font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
    .point { cursor: pointer; color: var(--main); }
    .point[data-zone="pain"] { color: var(--pain); }
    .point[data-zone="useless"] { color: var(--useless); }
    .point .mark { fill: currentColor; stroke: white; stroke-width: 2; }
    .point .hit { fill: transparent; }
    .point:hover .mark, .point:focus .mark, .point.is-selected .mark {
      stroke: var(--ink);
      stroke-width: 3;
    }
    .point.is-selected .halo { fill: none; stroke: var(--ink); stroke-width: 2; }
    .stack-count {
      fill: var(--ink);
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: 10px;
      font-weight: 700;
      text-anchor: middle;
    }
    .projection { stroke: var(--ink); stroke-width: 1.5; stroke-dasharray: 3 4; pointer-events: none; }
    .projection-label {
      fill: var(--ink);
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: 11px;
      font-weight: 700;
    }

    .tooltip {
      position: fixed;
      z-index: 10;
      width: min(300px, calc(100vw - 24px));
      border: 1px solid var(--ink);
      background: rgb(24 37 47 / 96%);
      color: white;
      padding: 10px 12px;
      box-shadow: 0 10px 30px rgb(24 37 47 / 25%);
      pointer-events: none;
    }
    .tooltip[hidden] { display: none; }
    .tooltip strong, .tooltip span { display: block; }
    .tooltip span {
      margin-top: 3px;
      color: #dce7ee;
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .72rem;
    }

    .inspector {
      min-width: 0;
      border-left: 1px solid var(--grid);
      background: #fbfdff;
      padding: 24px;
    }
    .inspector h2 {
      margin: 0 0 8px;
      font-family: ui-serif, Georgia, Cambria, "Times New Roman", serif;
      font-size: 1.45rem;
      font-weight: 600;
      overflow-wrap: anywhere;
    }
    .inspector-empty { color: var(--muted); }
    .metric-grid {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      margin: 18px 0;
      border-top: 1px solid var(--grid);
      border-left: 1px solid var(--grid);
    }
    .metric-grid > div {
      position: relative;
      padding: 10px;
      border-right: 1px solid var(--grid);
      border-bottom: 1px solid var(--grid);
    }
    .metric-grid > div:hover, .metric-grid > div:focus { background: #f2f6ff; }
    .metric-grid dt { color: var(--muted); font-size: .66rem; text-transform: uppercase; }
    .metric-grid dd { margin: 2px 0 0; font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-weight: 700; }
    .metric-definition {
      position: absolute;
      top: 35px;
      z-index: 20;
      visibility: hidden;
      width: min(260px, calc(100vw - 48px));
      border: 1px solid var(--ink);
      background: rgb(24 37 47 / 97%);
      color: white;
      padding: 10px 12px;
      box-shadow: 0 10px 30px rgb(24 37 47 / 25%);
      opacity: 0;
      text-transform: none;
      transition: opacity 120ms ease;
    }
    .metric-grid > div:nth-child(3n + 1) .metric-definition { left: 8px; }
    .metric-grid > div:nth-child(3n + 2) .metric-definition { left: 50%; transform: translateX(-50%); }
    .metric-grid > div:nth-child(3n) .metric-definition { right: 8px; }
    .metric-grid > div:hover .metric-definition,
    .metric-grid > div:focus .metric-definition {
      visibility: visible;
      opacity: 1;
    }
    .metric-definition strong {
      display: block;
      margin-bottom: 3px;
      font-size: .72rem;
      letter-spacing: .02em;
    }
    .metric-definition span {
      display: block;
      color: #dce7ee;
      font-size: .7rem;
      line-height: 1.45;
    }
    .exposed-note { margin: 0 0 6px; color: var(--muted); font-size: .8rem; }
    .class-heading { margin: 20px 0 8px; font-size: .8rem; letter-spacing: .06em; text-transform: uppercase; }
    .class-list, .coordinate-list { margin: 0; padding: 0; list-style: none; }
    .class-list { max-height: 390px; overflow: auto; border-top: 1px solid var(--grid); }
    .class-list li { padding: 9px 0; border-bottom: 1px solid var(--grid); }
    .class-list code { display: block; overflow-wrap: anywhere; font-size: .76rem; }
    .kind { color: var(--muted); font-size: .7rem; text-transform: uppercase; }
    .coordinate-list button {
      width: 100%;
      border: 0;
      border-bottom: 1px solid var(--grid);
      background: transparent;
      color: var(--main);
      padding: 8px 0;
      text-align: left;
      cursor: pointer;
      overflow-wrap: anywhere;
    }

    .cycle-notice {
      margin: 16px 0 0;
      border-left: 4px solid var(--pain);
      background: rgb(181 75 53 / 8%);
      padding: 12px 14px;
    }
    .cycle-notice strong { display: block; color: var(--pain); }
    .cycle-notice p { margin: 4px 0 10px; font-size: .8rem; }
    .cycle-link {
      border: 0;
      border-bottom: 1px solid currentColor;
      background: transparent;
      color: var(--pain);
      padding: 0;
      cursor: pointer;
      font-weight: 700;
    }

    .cycle-panel {
      margin-top: 18px;
      border: 1px solid rgb(181 75 53 / 45%);
      border-top: 5px solid var(--pain);
      background: var(--paper);
      box-shadow: var(--shadow);
    }
    .cycle-panel[hidden] { display: none; }
    .cycle-header { padding: 22px 24px 18px; }
    .cycle-header .eyebrow { color: var(--pain); }
    .cycle-header h2 {
      margin: 0;
      font-family: ui-serif, Georgia, Cambria, "Times New Roman", serif;
      font-size: clamp(1.55rem, 3vw, 2.2rem);
      font-weight: 600;
    }
    .cycle-header p:last-child { max-width: 780px; margin: 8px 0 0; color: var(--muted); }
    .cycle-group { border-top: 1px solid var(--grid); }
    .cycle-group > summary {
      padding: 16px 24px;
      cursor: pointer;
      font-weight: 700;
    }
    .cycle-group[open] > summary { background: rgb(181 75 53 / 6%); }
    .cycle-body { padding: 4px 24px 24px; }
    .cycle-label {
      margin: 18px 0 6px;
      color: var(--muted);
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .68rem;
      font-weight: 700;
      letter-spacing: .06em;
      text-transform: uppercase;
    }
    .cycle-path, .cycle-components { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
    .cycle-path code, .cycle-components code {
      border: 1px solid var(--grid);
      background: #f7fafc;
      padding: 4px 7px;
      overflow-wrap: anywhere;
    }
    .cycle-arrow { color: var(--pain); font-weight: 700; }
    .cycle-edges { border: 1px solid var(--grid); overflow: auto; }
    .cycle-edges tbody tr { cursor: default; }
    .cycle-edges tbody tr:hover, .cycle-edges tbody tr:focus-within { background: transparent; }
    .cycle-edges th:nth-child(2), .cycle-edges td:nth-child(2) { text-align: left; }
    .cycle-edges td:nth-child(-n+2) {
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      white-space: normal;
      overflow-wrap: anywhere;
    }
    .cycle-edges-omitted { margin: 6px 0 0; color: var(--muted); font-size: .78rem; }
    .cycle-wiring { margin: 18px 0 0; font-size: .84rem; }
    .dependency-edge { margin-top: 12px; border: 1px solid var(--grid); }
    .dependency-edge h3 {
      margin: 0;
      background: #f7fafc;
      padding: 10px 12px;
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .8rem;
      overflow-wrap: anywhere;
    }
    .class-dependency { padding: 11px 12px; border-top: 1px solid var(--grid); }
    .class-dependency > code { display: block; overflow-wrap: anywhere; }
    .evidence-list {
      max-height: 180px;
      margin: 7px 0 0;
      padding-left: 20px;
      color: var(--muted);
      font-size: .74rem;
      overflow: auto;
    }
    .evidence-list code { color: var(--ink); overflow-wrap: anywhere; }

    .wiring-panel {
      margin-top: 18px;
      border: 1px solid var(--grid);
      border-left: 4px solid var(--main);
      background: var(--paper);
      padding: 14px 24px;
      box-shadow: var(--shadow);
    }
    .wiring-panel p { max-width: 780px; margin: 0; color: var(--muted); font-size: .84rem; }
    .wiring-panel .wiring-notice { margin-bottom: 8px; color: var(--ink); font-weight: 700; }

    .out-of-scope-panel {
      margin-top: 18px;
      border: 1px solid var(--grid);
      border-top: 5px solid var(--main);
      background: var(--paper);
      box-shadow: var(--shadow);
    }
    .out-of-scope-header { padding: 22px 24px 0; }
    .out-of-scope-header h2 {
      margin: 0;
      font-family: ui-serif, Georgia, Cambria, "Times New Roman", serif;
      font-size: clamp(1.55rem, 3vw, 2.2rem);
      font-weight: 600;
    }
    .out-of-scope-header p { max-width: 780px; margin: 8px 0 0; color: var(--muted); font-size: .84rem; }
    .out-of-scope-total {
      margin: 16px 24px 0;
      border-left: 4px solid var(--main);
      background: rgb(36 87 197 / 7%);
      padding: 10px 14px;
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .84rem;
      font-weight: 700;
    }
    .out-of-scope-panel.is-empty { padding-bottom: 20px; }
    .out-of-scope-panel.is-empty .out-of-scope-total { border-left-color: #2f8f5b; background: rgb(47 143 91 / 8%); }
    .out-of-scope-subhead {
      margin: 0 0 10px;
      color: var(--muted);
      font-size: .78rem;
      letter-spacing: .06em;
      text-transform: uppercase;
    }
    .out-of-scope-groups { padding: 16px 24px 20px; }
    .out-of-scope-groups:empty { padding: 0; }
    .out-of-scope-components-head { padding: 4px 24px 12px; }
    .out-of-scope-table { border: 1px solid var(--grid); overflow: auto; }
    .out-of-scope-table tbody tr { cursor: default; }
    .out-of-scope-table tbody tr:hover, .out-of-scope-table tbody tr:focus-within { background: transparent; }
    .out-of-scope-table td:first-child {
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      white-space: normal;
      overflow-wrap: anywhere;
    }
    .out-of-scope-toggle {
      margin-top: 10px;
      border: 1px solid var(--ink);
      border-radius: 0;
      background: var(--paper);
      color: var(--ink);
      padding: 7px 14px;
      cursor: pointer;
      font-size: .78rem;
    }
    .out-of-scope-toggle:hover { background: var(--ink); color: white; }
    .out-of-scope-component { border-top: 1px solid var(--grid); }
    .out-of-scope-component > summary { padding: 14px 24px; cursor: pointer; font-weight: 700; overflow-wrap: anywhere; }
    .out-of-scope-component[open] > summary { background: rgb(36 87 197 / 6%); }
    .out-of-scope-body { padding: 4px 24px 20px; }
    .out-of-scope-group { margin-top: 12px; border: 1px solid var(--grid); }
    .out-of-scope-group h4 {
      margin: 0;
      background: #f7fafc;
      padding: 10px 12px;
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: .8rem;
      overflow-wrap: anywhere;
    }
    .out-of-scope-counts { margin: 0; padding: 9px 12px; border-top: 1px solid var(--grid); color: var(--muted); font-size: .76rem; }
    .out-of-scope-evidence {
      max-height: 220px;
      margin: 0;
      padding: 8px 12px 10px 32px;
      border-top: 1px solid var(--grid);
      color: var(--muted);
      font-size: .74rem;
      overflow: auto;
    }
    .out-of-scope-evidence li { padding: 2px 0; }
    .out-of-scope-evidence code { color: var(--ink); overflow-wrap: anywhere; }

    .table-panel {
      margin-top: 18px;
      border: 1px solid var(--grid);
      background: var(--paper);
      box-shadow: var(--shadow);
      overflow: auto;
    }
    table { width: 100%; border-collapse: collapse; font-size: .82rem; }
    caption { padding: 14px 16px; text-align: left; font-weight: 700; }
    th, td { padding: 10px 12px; border-top: 1px solid var(--grid); text-align: right; white-space: nowrap; }
    th { color: var(--muted); font-size: .68rem; letter-spacing: .05em; text-transform: uppercase; }
    th:first-child, td:first-child { text-align: left; }
    tbody tr { cursor: pointer; }
    tbody tr:hover, tbody tr:focus-within { background: #f2f6ff; }
    .component-button {
      border: 0;
      background: transparent;
      color: var(--main);
      padding: 0;
      text-align: left;
      cursor: pointer;
    }
    .empty-row { color: var(--muted); text-align: center !important; padding: 28px; }

    .legend {
      display: flex;
      flex-wrap: wrap;
      gap: 14px;
      margin: 10px 0 0;
      padding: 0;
      list-style: none;
      color: var(--muted);
      font-size: .72rem;
    }
    .legend i { display: inline-block; width: 10px; height: 10px; margin-right: 5px; background: var(--main); }
    .legend .pain { background: var(--pain); }
    .legend .useless { background: var(--useless); transform: rotate(45deg); }
    .representation-note {
      max-width: 760px;
      margin: 10px 0 0;
      color: var(--muted);
      font-size: .72rem;
    }

    @media (max-width: 900px) {
      .masthead, .workspace { grid-template-columns: 1fr; }
      .masthead-side { justify-items: stretch; }
      .summary { width: 100%; }
      .coverage-ledger { grid-template-columns: repeat(3, minmax(0, 1fr)); }
      .coverage-ledger div:nth-child(4) { border-top: 1px solid var(--grid); border-left: 0; }
      .coverage-ledger div:nth-child(5) { border-top: 1px solid var(--grid); grid-column: 2 / -1; }
      .toolbar { grid-template-columns: 1fr 1fr; }
      .inspector { border-top: 1px solid var(--grid); border-left: 0; }
      .diagnostic-item { grid-template-columns: minmax(230px, 1fr) minmax(220px, 1fr); }
      .diagnostic-cell:last-child { grid-column: 1 / -1; border-top: 1px solid var(--grid); border-left: 0; }
    }

    @media (max-width: 580px) {
      .shell { width: min(100% - 20px, 1500px); padding-top: 24px; }
      .toolbar { grid-template-columns: 1fr; }
      .summary { grid-template-columns: repeat(2, minmax(88px, 1fr)); }
      .summary div { padding: 10px; }
      .summary div:nth-child(3) { border-top: 1px solid var(--grid); border-left: 0; }
      .summary div:nth-child(4) { border-top: 1px solid var(--grid); }
      .coverage-lead { grid-template-columns: 1fr; gap: 8px; }
      .coverage-ledger { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .coverage-ledger div:nth-child(n) { border-top: 1px solid var(--grid); border-left: 0; }
      .coverage-ledger div:nth-child(even) { border-left: 1px solid var(--grid); }
      .coverage-ledger div:nth-child(-n + 2) { border-top: 0; }
      .coverage-ledger div:last-child { grid-column: 1 / -1; }
      .diagnostic-item { grid-template-columns: 1fr; }
      .diagnostic-cell + .diagnostic-cell { border-top: 1px solid var(--grid); border-left: 0; }
      .diagnostic-cell:last-child { grid-column: auto; }
      .plot-panel { padding: 8px; }
      #ia-chart { min-height: 340px; }
    }

    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { scroll-behavior: auto !important; transition: none !important; }
    }

    @media (forced-colors: active) {
      .point .mark, .main-sequence, .projection { forced-color-adjust: auto; }
    }
  </style>
</head>
<body>
  <main class="shell">
    <header class="masthead">
      <div>
        <p class="eyebrow" data-i18n="eyebrow">psap / architecture inspection board</p>
        <h1 data-i18n="headline">Instability / Abstractness Analysis</h1>
        <p class="dek" data-i18n="description">Each point is a namespace component. Hover for its SAP metrics; select it to inspect the classes gathered beneath that point.</p>
      </div>
      <div class="masthead-side">
        <div class="field language-field">
          <label for="language" data-i18n="language">Language</label>
          <select id="language">
            <option value="en" selected>English</option>
            <option value="ja">日本語</option>
          </select>
        </div>
        <dl class="summary" aria-label="Analysis summary" data-i18n-aria-label="analysisSummary">
          <div><dt data-i18n="components">Components</dt><dd id="summary-components">—</dd></div>
          <div><dt data-i18n="plotted">Plotted</dt><dd id="summary-plotted">—</dd></div>
          <div><dt data-i18n="meanDistance">Mean D</dt><dd id="summary-distance">—</dd></div>
          <div><dt data-i18n="cycleGroups">Cycle groups</dt><dd id="summary-cycles">—</dd></div>
        </dl>
      </div>
    </header>

    <section id="coverage-panel" class="coverage-panel" aria-labelledby="coverage-heading" hidden>
      <div class="coverage-lead">
        <p id="coverage-ratio" class="coverage-ratio">—</p>
        <div class="coverage-copy">
          <h2 id="coverage-heading" data-i18n="analysisCoverage">Analysis coverage</h2>
          <p id="coverage-description">—</p>
        </div>
      </div>
      <progress id="coverage-meter" class="coverage-meter" max="1" value="0"></progress>
      <dl class="coverage-ledger">
        <div><dt data-i18n="discoveredFiles">Discovered</dt><dd id="coverage-discovered">—</dd></div>
        <div><dt data-i18n="selectedFiles">Selected</dt><dd id="coverage-selected">—</dd></div>
        <div><dt data-i18n="analyzedFiles">Analyzed</dt><dd id="coverage-analyzed">—</dd></div>
        <div><dt data-i18n="excludedFiles">Excluded</dt><dd id="coverage-excluded">—</dd></div>
        <div><dt data-i18n="skippedFiles">Skipped</dt><dd id="coverage-skipped">—</dd></div>
      </dl>
      <p class="coverage-limit" data-i18n="coverageLimit">File coverage does not include dynamic or configuration-only dependencies.</p>
    </section>

    <section id="warning-panel" class="warning-panel" aria-labelledby="warning-heading" hidden>
      <header class="warning-header"><h2 id="warning-heading" data-i18n="analysisDiagnostics">Analysis notices</h2><span id="warning-count" class="warning-count">0</span></header>
      <div class="warning-body">
        <div id="diagnostic-list" class="diagnostic-list"></div>
        <ul id="warning-list" class="warning-list" hidden></ul>
      </div>
    </section>

    <section class="toolbar" aria-label="Graph filters" data-i18n-aria-label="graphFilters">
      <div class="field">
        <label for="search" data-i18n="findComponent">Find a component or class</label>
        <input id="search" type="search" placeholder="e.g. Domain or UserRepository" data-i18n-placeholder="searchPlaceholder" autocomplete="off">
      </div>
      <div class="field">
        <label for="zone-filter" data-i18n="zone">Zone</label>
        <select id="zone-filter">
          <option value="all" data-i18n="allZones">All zones</option>
          <option value="none" data-i18n="mainSequence">Main sequence</option>
          <option value="pain" data-i18n="painZone">Pain zone</option>
          <option value="useless" data-i18n="uselessZone">Useless zone</option>
        </select>
      </div>
      <div class="field">
        <label for="distance-filter" data-i18n="minimumDistance">Minimum distance (D)</label>
        <div class="range-line">
          <input id="distance-filter" type="range" min="0" max="1" step="0.01" value="0">
          <output id="distance-output" for="distance-filter">0.00</output>
        </div>
      </div>
      <button id="reset" class="reset" type="button" data-i18n="resetFilters">Reset filters</button>
    </section>

    <section class="workspace">
      <div class="plot-panel">
        <div class="plot-meta">
          <strong id="result-count" aria-live="polite" data-i18n="loadingComponents">Loading components…</strong>
          <span data-i18n="keyboardHelp">Keyboard: Tab to a point, Enter to select, Esc to clear.</span>
        </div>
        <div class="plot-wrap">
          <svg id="ia-chart" viewBox="0 0 640 620" role="group" aria-label="SAP instability and abstractness graph" aria-describedby="chart-description" data-i18n-aria-label="chartTitle">
            <desc id="chart-description" data-i18n="chartDescription">Instability runs from zero to one on the horizontal axis. Abstractness runs from zero to one on the vertical axis. Select a point to inspect its component classes.</desc>
            <g aria-hidden="true">
              <path class="zone-pain" d="M70 570 L70 300 A270 270 0 0 1 340 570 Z"></path>
              <path class="zone-useless" d="M610 30 L340 30 A270 270 0 0 0 610 300 Z"></path>
              <line class="grid-line" x1="70" y1="435" x2="610" y2="435"></line>
              <line class="grid-line" x1="70" y1="300" x2="610" y2="300"></line>
              <line class="grid-line" x1="70" y1="165" x2="610" y2="165"></line>
              <line class="grid-line" x1="205" y1="30" x2="205" y2="570"></line>
              <line class="grid-line" x1="340" y1="30" x2="340" y2="570"></line>
              <line class="grid-line" x1="475" y1="30" x2="475" y2="570"></line>
              <line class="axis-line" x1="70" y1="30" x2="70" y2="570"></line>
              <line class="axis-line" x1="70" y1="570" x2="610" y2="570"></line>
              <line class="main-sequence" x1="70" y1="30" x2="610" y2="570"></line>
              <text class="chart-copy zone-copy" x="92" y="545" data-i18n="painZone">Pain zone</text>
              <text class="chart-copy zone-copy" x="588" y="56" text-anchor="end" data-i18n="uselessZone">Useless zone</text>
              <text class="chart-copy" x="350" y="286" transform="rotate(45 350 286)" data-i18n="mainSequenceFormula">Main sequence · A + I = 1</text>
              <text class="chart-copy" x="70" y="590" text-anchor="middle">0</text>
              <text class="chart-copy" x="205" y="590" text-anchor="middle">.25</text>
              <text class="chart-copy" x="340" y="590" text-anchor="middle">.50</text>
              <text class="chart-copy" x="475" y="590" text-anchor="middle">.75</text>
              <text class="chart-copy" x="610" y="590" text-anchor="middle">1</text>
              <text class="chart-copy" x="55" y="574" text-anchor="end">0</text>
              <text class="chart-copy" x="55" y="439" text-anchor="end">.25</text>
              <text class="chart-copy" x="55" y="304" text-anchor="end">.50</text>
              <text class="chart-copy" x="55" y="169" text-anchor="end">.75</text>
              <text class="chart-copy" x="55" y="34" text-anchor="end">1</text>
              <text class="chart-copy" x="340" y="613" text-anchor="middle" data-i18n="instabilityAxis">Instability (I)</text>
              <text class="chart-copy" x="15" y="300" text-anchor="middle" transform="rotate(-90 15 300)" data-i18n="abstractnessAxis">Abstractness (A)</text>
            </g>
            <g id="projection-layer" aria-hidden="true"></g>
            <g id="point-layer"></g>
          </svg>
          <div id="tooltip" class="tooltip" role="tooltip" hidden><strong></strong><span></span></div>
        </div>
        <ul class="legend" aria-label="Point legend" data-i18n-aria-label="pointLegend">
          <li><i></i><span data-i18n="mainSequence">Main sequence</span></li>
          <li><i class="pain"></i><span data-i18n="painZone">Pain zone</span></li>
          <li><i class="useless"></i><span data-i18n="uselessZone">Useless zone</span></li>
        </ul>
        <p class="representation-note" data-i18n="representationNote">Zone display: this HTML report draws the radius-based boundaries used by psap. Mermaid quadrant charts show the same zone concepts as quadrant labels, so their shapes are an approximation. Point metrics and coordinates come from the same analysis.</p>
      </div>

      <aside id="inspector" class="inspector" aria-live="polite" aria-label="Selected component" data-i18n-aria-label="selectedComponent">
        <p class="eyebrow" data-i18n="selectedComponent">Selected component</p>
        <h2 data-i18n="noComponentSelected">No component selected</h2>
        <p class="inspector-empty" data-i18n="inspectorEmpty">Choose a point or a row below. Its SAP metrics and contained classes will stay pinned here.</p>
      </aside>
    </section>

    <section class="table-panel" aria-label="Component data" data-i18n-aria-label="componentData">
      <table>
        <caption data-i18n="matchingComponents">Components matching the current filters</caption>
        <thead><tr><th scope="col" data-i18n="component">Component</th><th scope="col" data-i18n="types">Types</th><th scope="col">Ca</th><th scope="col">Ce</th><th scope="col">I</th><th scope="col">A</th><th scope="col">D</th><th scope="col" data-i18n="zone">Zone</th></tr></thead>
        <tbody id="component-rows"></tbody>
      </table>
    </section>

    <!-- Placed after the component table: the chart and that table both react to
         the toolbar filters and belong together, while this panel always shows
         the whole project. -->
    <section id="out-of-scope-panel" class="out-of-scope-panel" aria-labelledby="out-of-scope-heading">
      <header class="out-of-scope-header">
        <p class="eyebrow" data-i18n="outOfScopeEyebrow">Analysis scope</p>
        <h2 id="out-of-scope-heading" data-i18n="outOfScopeHeading">Dependencies outside analysis scope</h2>
        <p data-i18n="outOfScopeIntro">Classes referenced by the analyzed code that belong to no component in this analysis, grouped by the namespace of the referenced class.</p>
        <p data-i18n="outOfScopeHelp">These references are not counted in Ca, Ce, I, A or D. PHP built-in types are excluded from this list.</p>
      </header>
      <p id="out-of-scope-summary" class="out-of-scope-total">—</p>
      <div id="out-of-scope-groups" class="out-of-scope-groups"></div>
      <div id="out-of-scope-components"></div>
    </section>

    <!-- Kept outside the cycle panel, which is hidden when no cycle was found:
         ignoring wiring classes can be the very reason there is none. -->
    <div id="wiring-panel" class="wiring-panel" hidden>
      <p id="wiring-notice" class="wiring-notice" hidden></p>
      <p data-i18n="wiringHelp">A wiring class registers implementations in a DI container. psap detects one by a known base class such as a Laravel ServiceProvider, or by --composition-root. This is a label, not a judgement of the dependency.</p>
    </div>

    <section id="cycle-panel" class="cycle-panel" aria-labelledby="cycle-heading" hidden>
      <header class="cycle-header">
        <p class="eyebrow" data-i18n="adpViolation">ADP violation</p>
        <h2 id="cycle-heading" data-i18n="cycleHeading">Circular dependencies detected</h2>
        <p data-i18n="cycleIntro">Each group shows one representative shortest path and the class-level evidence that creates its component dependencies.</p>
      </header>
      <div id="cycle-groups"></div>
    </section>
  </main>

  <script id="psap-data" type="application/json">__PSAP_DATA__</script>
  <script>
    (() => {
      'use strict';

      const messages = {
        en: {
          documentTitle: 'psap — Interactive I/A report',
          eyebrow: 'psap / architecture inspection board',
          headline: 'Instability / Abstractness Analysis',
          description: 'Each point is a namespace component. Hover for its SAP metrics; select it to inspect the classes gathered beneath that point.',
          language: 'Language',
          analysisSummary: 'Analysis summary',
          analysisCoverage: 'Analysis coverage',
          coverageDescription: '{analyzed} of {selected} selected PHP files analyzed.',
          coverageMeterLabel: 'Analysis coverage: {ratio}',
          coverageLimit: 'File coverage does not include dynamic or configuration-only dependencies.',
          discoveredFiles: 'Discovered',
          selectedFiles: 'Selected',
          analyzedFiles: 'Analyzed',
          excludedFiles: 'Excluded',
          skippedFiles: 'Skipped',
          analysisDiagnostics: 'Analysis notices',
          diagnosticLocation: 'Source location',
          diagnosticAction: 'Recommended next step',
          diagnosticDetails: 'Details',
          diagnosticNoLocation: 'No source location was recorded.',
          diagnosticNoAction: 'Review the diagnostic details and analysis settings.',
          diagnosticUnknown: 'The analyzer reported an unrecognized diagnostic: {code}.',
          severityInfo: 'Info',
          severityWarning: 'Warning',
          severityError: 'Error',
          diagnosticSourceReadFailed: 'Source file could not be read and was skipped.',
          diagnosticSourceInvalidUtf8: 'Source file is not valid UTF-8 and was skipped.',
          diagnosticSourceParseFailed: 'Source file could not be parsed and was skipped.',
          diagnosticSourceNameResolutionFailed: 'Names in the source file could not be resolved and it was skipped.',
          diagnosticDeclarationDuplicateFqcn: 'Declarations with the same FQCN were merged.',
          diagnosticDeclarationKindConflict: 'Declarations with the same FQCN use different type kinds.',
          diagnosticAnalysisNoTypes: 'No analyzable classes, interfaces, traits, or enums were found.',
          diagnosticAnalysisSingleComponentDepth: 'All types were grouped into one component at the current namespace depth.',
          diagnosticAnalysisSingleComponentUnevaluable: 'Only one component was found, so inter-component Ca, Ce, I, D, and cycles cannot be evaluated.',
          actionCheckPermissions: 'Check the file path and read permissions.',
          actionExcludeFile: 'Exclude the file with --exclude if it is outside the intended analysis scope.',
          actionConvertToUtf8: 'Convert the file to UTF-8.',
          actionFixSource: 'Fix the PHP source code.',
          actionReviewDuplicate: 'Review the duplicate declarations and keep a single compatible definition.',
          actionReviewSourcePaths: 'Review the source paths and exclusion patterns.',
          actionIncreaseDepth: 'Increase --depth to inspect finer component boundaries.',
          actionReviewComponentBoundary: 'Review the selected source scope and component boundary.',
          components: 'Components',
          plotted: 'Plotted',
          meanDistance: 'Mean D',
          cycleGroups: 'Cycle groups',
          adpViolation: 'ADP violation',
          cycleHeading: 'Circular dependencies detected',
          cycleIntro: 'Each group shows one representative shortest path and the class-level evidence that creates its component dependencies.',
          cycleGroupSummary: 'Cycle {number} · {count} components · {relation}',
          hierarchicalNamespaces: 'hierarchical namespaces',
          peerNamespaces: 'peer namespaces',
          representativePath: 'Representative shortest path',
          involvedComponents: 'Components in this cycle',
          omittedFromPath: 'Not shown in the representative path',
          edgesInCycle: 'Edges in this cycle',
          edgeFrom: 'From',
          edgeTo: 'To',
          edgeClassDependencies: 'Class dependencies',
          edgeOppositeDirection: 'Opposite direction',
          edgeInRepresentativePath: 'In representative path',
          edgeInRepresentativePathYes: 'yes',
          edgeWiring: 'From wiring classes',
          edgesOmitted: 'Additional edges omitted: {count}',
          edgesOmittedWiring: 'Class dependencies from wiring classes in the omitted edges',
          cycleWithoutWiringNone: 'Without dependencies from wiring classes, no cycle remains among these components.',
          cycleWithoutWiringRemains: 'Without dependencies from wiring classes, a cycle remains among these components.',
          wiringIgnoredNotice: 'Cycle detection ignored class dependencies from wiring classes (--ignore-wiring). Ignored class dependencies',
          wiringHelp: 'A wiring class registers implementations in a DI container. psap detects one by a known base class such as a Laravel ServiceProvider, or by --composition-root. This is a label, not a judgement of the dependency.',
          dependencyEvidence: 'Dependency evidence',
          noClassDependencies: 'No class dependencies were recorded for this edge.',
          noSourceEvidence: 'No source-location evidence was recorded.',
          evidenceAt: '{kind} at {file}:{line}',
          componentInCycle: 'Part of 1 cycle group',
          componentInCycles: 'Part of {count} cycle groups',
          cycleInspectorText: 'This component participates in a circular dependency.',
          showCycleDetails: 'Show cycle details',
          outOfScopeEyebrow: 'Analysis scope',
          outOfScopeHeading: 'Dependencies outside analysis scope',
          outOfScopeIntro: 'Classes referenced by the analyzed code that belong to no component in this analysis, grouped by the namespace of the referenced class.',
          outOfScopeHelp: 'These references are not counted in Ca, Ce, I, A or D. PHP built-in types are excluded from this list.',
          outOfScopeSummary: 'Distinct classes {classes} · Namespaces {namespaces}',
          outOfScopeNone: 'None (0)',
          outOfScopeNamespaceHeading: 'Namespaces referenced from the analyzed code',
          outOfScopeNamespace: 'Namespace',
          outOfScopeClasses: 'Classes',
          outOfScopeSources: 'Referencing classes',
          outOfScopeShowAll: 'Show all {count} namespaces',
          outOfScopeShowTop: 'Show only the top {count}',
          outOfScopeComponentsHeading: 'Breakdown by component',
          outOfScopeComponentSummary: '{name} · Classes {classes} · Namespaces {namespaces}',
          outOfScopeGroupCounts: 'Classes {classes} · Referencing classes {sources}',
          outOfScopeNoEvidence: 'No source-location evidence was recorded.',
          outOfScopeEvidence: '{source} → {target} · {kind} at {file}:{line}',
          graphFilters: 'Graph filters',
          findComponent: 'Find a component or class',
          searchPlaceholder: 'e.g. Domain or UserRepository',
          zone: 'Zone',
          allZones: 'All zones',
          mainSequence: 'Main sequence',
          painZone: 'Pain zone',
          uselessZone: 'Useless zone',
          minimumDistance: 'Minimum distance (D)',
          resetFilters: 'Reset filters',
          loadingComponents: 'Loading components…',
          keyboardHelp: 'Keyboard: Tab to a point, Enter to select, Esc to clear.',
          chartTitle: 'SAP instability and abstractness graph',
          chartDescription: 'Instability runs from zero to one on the horizontal axis. Abstractness runs from zero to one on the vertical axis. Select a point to inspect its component classes.',
          mainSequenceFormula: 'Main sequence · A + I = 1',
          instabilityAxis: 'Instability (I)',
          abstractnessAxis: 'Abstractness (A)',
          pointLegend: 'Point legend',
          representationNote: 'Zone display: this HTML report draws the radius-based boundaries used by psap. Mermaid quadrant charts show the same zone concepts as quadrant labels, so their shapes are an approximation. Point metrics and coordinates come from the same analysis.',
          selectedComponent: 'Selected component',
          noComponentSelected: 'No component selected',
          inspectorEmpty: 'Choose a point or a row below. Its SAP metrics and contained classes will stay pinned here.',
          componentData: 'Component data',
          matchingComponents: 'Components matching the current filters',
          component: 'Component',
          types: 'Types',
          kindConcrete: 'concrete',
          kindInterface: 'interface',
          kindAbstract: 'abstract',
          kindEnum: 'enum',
          kindTrait: 'trait',
          metricIName: 'Instability (I)',
          metricIHelp: 'Ce / (Ca + Ce). Near 0 means stable; near 1 means unstable.',
          metricAName: 'Abstractness (A)',
          metricAHelp: 'Abstract types / all types. 0 means fully concrete; 1 means fully abstract.',
          metricDName: 'Distance from main sequence (D)',
          metricDHelp: '|A + I - 1|. Near 0 means abstractness and stability are well balanced.',
          metricCaName: 'Afferent coupling (Ca)',
          metricCaHelp: 'Number of external classes that depend on classes in this component. Higher means more classes rely on it.',
          metricCeName: 'Efferent coupling (Ce)',
          metricCeHelp: 'Number of classes in this component that depend on external classes. Higher means it relies on more outside classes.',
          metricTypesName: 'Types',
          metricTypesHelp: 'Number of class, interface, abstract class, enum, and trait declarations in this component.',
          exposedTypes: 'Exposed types',
          exposedA: 'Exposed A',
          exposedD: 'Exposed D',
          metricExposedTypesName: 'Exposed types',
          metricExposedTypesHelp: 'Types referenced from other components / all types in this component.',
          metricExposedAName: 'Exposed abstractness',
          metricExposedAHelp: 'Interfaces, abstract classes and enums / exposed types. This value is separate from abstractness (A). N/A when no type is referenced from other components.',
          metricExposedDName: 'Distance by exposed abstractness',
          metricExposedDHelp: '|Exposed A + I - 1|. Exposed A is separate from abstractness (A). N/A when no type is referenced from other components.',
          exposedZone: 'Zone by exposed types: {zone}',
          exposedWiringIgnored: 'References from wiring classes are not counted (--ignore-wiring).',
          pointLabel: '{name}. I {i}, A {a}, D {d}',
          stackedPointLabel: '{count} components at I {i}, A {a}',
          sameCoordinates: '{name} + {count} at same coordinates',
          tooltipMetrics: 'I {i} · A {a} · D {d} · Ca {ca} · Ce {ce} · {count} types',
          typesAndZone: '{count} types · {zone}',
          componentsSharePoint: '{count} components share this point',
          containedClasses: 'Contained classes',
          noClasses: 'No class declarations were recorded.',
          noMatches: 'No components match these filters. Reset filters to see the full report.',
          resultCount: '{shown} of {total} plotted components shown',
        },
        ja: {
          documentTitle: 'psap — 対話型I/Aレポート',
          eyebrow: 'psap / architecture inspection board',
          headline: 'Instability / Abstractness Analysis',
          description: '各点は名前空間コンポーネントを表します。マウスを重ねるとSAP指標を、選択するとその点に含まれるクラスを確認できます。',
          language: '表示言語',
          analysisSummary: '解析概要',
          analysisCoverage: '解析カバレッジ',
          coverageDescription: '選択したPHPファイル{selected}件中{analyzed}件を解析しました。',
          coverageMeterLabel: '解析カバレッジ: {ratio}',
          coverageLimit: 'ファイルカバレッジには、動的参照や設定ファイルだけに書かれた依存は含まれません。',
          discoveredFiles: '発見',
          selectedFiles: '選択',
          analyzedFiles: '解析済み',
          excludedFiles: '除外',
          skippedFiles: 'スキップ',
          analysisDiagnostics: '解析上の注意',
          diagnosticLocation: 'ソース位置',
          diagnosticAction: '推奨する次の対応',
          diagnosticDetails: '詳細',
          diagnosticNoLocation: 'ソース位置は記録されていません。',
          diagnosticNoAction: '診断の詳細と解析設定を確認してください。',
          diagnosticUnknown: '未対応の診断コードが報告されました: {code}。',
          severityInfo: '情報',
          severityWarning: '警告',
          severityError: 'エラー',
          diagnosticSourceReadFailed: 'ファイルを読み込めないためスキップしました。',
          diagnosticSourceInvalidUtf8: 'UTF-8として解釈できないためスキップしました。',
          diagnosticSourceParseFailed: 'パースエラーのためスキップしました。',
          diagnosticSourceNameResolutionFailed: '名前解決エラーのためスキップしました。',
          diagnosticDeclarationDuplicateFqcn: '複数ファイルに同じFQCNの宣言があるため統合しました。',
          diagnosticDeclarationKindConflict: '同じFQCNに異なる型種別の宣言があります。',
          diagnosticAnalysisNoTypes: '解析可能なクラス、インターフェース、トレイト、enumが見つかりませんでした。',
          diagnosticAnalysisSingleComponentDepth: '現在の名前空間深度では、すべての型が1コンポーネントにまとめられています。',
          diagnosticAnalysisSingleComponentUnevaluable: 'コンポーネントが1件のみのため、コンポーネント間のCa、Ce、I、D、循環依存は評価できません。',
          actionCheckPermissions: 'ファイルのパスと読み取り権限を確認してください。',
          actionExcludeFile: '解析対象外なら--excludeでファイルを除外してください。',
          actionConvertToUtf8: 'ファイルをUTF-8へ変換してください。',
          actionFixSource: 'PHPソースコードを修正してください。',
          actionReviewDuplicate: '重複した宣言を確認し、互換性のある定義を1つにしてください。',
          actionReviewSourcePaths: 'ソースパスと除外パターンを確認してください。',
          actionIncreaseDepth: 'より細かく分析する場合は--depthを増やしてください。',
          actionReviewComponentBoundary: '解析対象とコンポーネント境界を確認してください。',
          components: 'コンポーネント',
          plotted: 'プロット',
          meanDistance: '平均D',
          cycleGroups: '循環グループ',
          adpViolation: 'ADP違反',
          cycleHeading: '循環依存が検出されました',
          cycleIntro: '各グループには代表となる最短経路と、コンポーネント間依存を生むクラス単位の根拠を表示します。',
          cycleGroupSummary: '循環 {number} · {count}コンポーネント · {relation}',
          hierarchicalNamespaces: '親子関係の名前空間',
          peerNamespaces: '並列関係の名前空間',
          representativePath: '代表となる最短経路',
          involvedComponents: 'この循環に含まれるコンポーネント',
          omittedFromPath: '代表経路に含まれないコンポーネント',
          edgesInCycle: 'この循環の中の依存',
          edgeFrom: '依存元',
          edgeTo: '依存先',
          edgeClassDependencies: 'クラス依存',
          edgeOppositeDirection: '逆向き',
          edgeInRepresentativePath: '代表経路',
          edgeInRepresentativePathYes: '含む',
          edgeWiring: 'DIコンテナへの登録を担うクラスから',
          edgesOmitted: '省略した依存 {count}本',
          edgesOmittedWiring: '省略した依存のうち、DIコンテナへの登録を担うクラスからのクラス依存',
          cycleWithoutWiringNone: 'DIコンテナへの登録を担うクラスからの依存を除くと、これらのコンポーネントの間に循環は残りません。',
          cycleWithoutWiringRemains: 'DIコンテナへの登録を担うクラスからの依存を除いても、これらのコンポーネントの間に循環が残ります。',
          wiringIgnoredNotice: '循環の検出から、DIコンテナへの登録を担うクラスからの依存を除いています（--ignore-wiring）。除いたクラス依存',
          wiringHelp: 'DIコンテナへの登録を担うクラスとは、「このインターフェイスの中身はこのクラス」とDIコンテナに登録するクラスです。LaravelのServiceProviderなど既知の基底クラスの継承か、--composition-rootの指定で見分けます。ラベルであり、依存の良し悪しは示しません。',
          dependencyEvidence: '依存の根拠',
          noClassDependencies: 'この辺にはクラス単位の依存が記録されていません。',
          noSourceEvidence: 'ソース位置の根拠は記録されていません。',
          evidenceAt: '{kind}（{file}:{line}）',
          componentInCycle: '1件の循環グループに含まれます',
          componentInCycles: '{count}件の循環グループに含まれます',
          cycleInspectorText: 'このコンポーネントは循環依存に関与しています。',
          showCycleDetails: '循環の詳細を表示',
          outOfScopeEyebrow: '解析スコープ',
          outOfScopeHeading: '解析対象外依存',
          outOfScopeIntro: '解析対象コードが参照しているが、この解析ではどのコンポーネントにも属さないクラスです。参照先クラスの名前空間で束ねています。',
          outOfScopeHelp: 'これらの参照はCa、Ce、I、A、Dに算入されません。PHP組み込みの型は集計から除外しています。',
          outOfScopeSummary: '重複を除いたクラス数 {classes} · 名前空間 {namespaces}',
          outOfScopeNone: '該当なし (0)',
          outOfScopeNamespaceHeading: '解析対象コードが参照している名前空間',
          outOfScopeNamespace: '名前空間',
          outOfScopeClasses: 'クラス数',
          outOfScopeSources: '参照元クラス数',
          outOfScopeShowAll: '{count}件すべて表示',
          outOfScopeShowTop: '上位{count}件のみ表示',
          outOfScopeComponentsHeading: 'コンポーネント別の内訳',
          outOfScopeComponentSummary: '{name} · クラス数 {classes} · 名前空間 {namespaces}',
          outOfScopeGroupCounts: 'クラス数 {classes} · 参照元クラス数 {sources}',
          outOfScopeNoEvidence: 'ソース位置の根拠は記録されていません。',
          outOfScopeEvidence: '{source} → {target} · {kind}（{file}:{line}）',
          graphFilters: 'グラフの絞り込み',
          findComponent: 'コンポーネントまたはクラスを検索',
          searchPlaceholder: '例: Domain、UserRepository',
          zone: 'ゾーン',
          allZones: 'すべてのゾーン',
          mainSequence: '主系列',
          painZone: '苦痛ゾーン',
          uselessZone: '無駄ゾーン',
          minimumDistance: '最小距離 (D)',
          resetFilters: '絞り込みを解除',
          loadingComponents: 'コンポーネントを読み込み中…',
          keyboardHelp: 'キーボード: Tabで点へ移動、Enterで選択、Escで解除。',
          chartTitle: 'SAP 不安定度・抽象度グラフ',
          chartDescription: '横軸は0から1までの不安定度、縦軸は0から1までの抽象度です。点を選ぶとコンポーネントに含まれるクラスを確認できます。',
          mainSequenceFormula: '主系列 · A + I = 1',
          instabilityAxis: '不安定度 (I)',
          abstractnessAxis: '抽象度 (A)',
          pointLegend: '点の凡例',
          representationNote: 'ゾーン表示: このHTMLレポートはpsapの実際の判定と同じ円弧境界を描きます。MermaidのquadrantChartは同じ概念を象限ラベルで近似します。点の指標と座標は同じ解析結果です。',
          selectedComponent: '選択中のコンポーネント',
          noComponentSelected: 'コンポーネントが選択されていません',
          inspectorEmpty: 'グラフの点または下の一覧を選ぶと、SAP指標と含まれるクラスをここに固定表示します。',
          componentData: 'コンポーネントデータ',
          matchingComponents: '現在の絞り込みに一致するコンポーネント',
          component: 'コンポーネント',
          types: '型数',
          kindConcrete: '具象クラス',
          kindInterface: 'インターフェース',
          kindAbstract: '抽象クラス',
          kindEnum: 'enum',
          kindTrait: 'トレイト',
          metricIName: '不安定度 (I)',
          metricIHelp: 'Ce / (Ca + Ce)。0に近いほど安定、1に近いほど不安定です。',
          metricAName: '抽象度 (A)',
          metricAHelp: '抽象型数 / 総型数。0はすべて具象、1はすべて抽象です。',
          metricDName: '主系列からの距離 (D)',
          metricDHelp: '|A + I - 1|。0に近いほど抽象度と安定度のバランスがよいことを示します。',
          metricCaName: '求心性結合度 (Ca)',
          metricCaHelp: 'このコンポーネント内のクラスに依存する外部クラスの数です。大きいほど多くのクラスから使われています。',
          metricCeName: '遠心性結合度 (Ce)',
          metricCeHelp: '外部クラスに依存する、このコンポーネント内のクラスの数です。大きいほど多くの外部クラスを使っています。',
          metricTypesName: '型数',
          metricTypesHelp: 'このコンポーネントに含まれるクラス、インターフェース、抽象クラス、enum、トレイトの宣言数です。',
          exposedTypes: '見える型',
          exposedA: '見える型のA',
          exposedD: '見える型のD',
          metricExposedTypesName: '利用元から見える型',
          metricExposedTypesHelp: 'ほかのコンポーネントから参照されている型の数 / このコンポーネントの総型数です。',
          metricExposedAName: '利用元から見える抽象度',
          metricExposedAHelp: '利用元から見える型のうち、インターフェース、抽象クラス、enumの割合です。抽象度 (A) とは別の値です。ほかのコンポーネントから参照されている型がなければN/Aです。',
          metricExposedDName: '利用元から見える抽象度での主系列からの距離',
          metricExposedDHelp: '|利用元から見える抽象度 + I - 1|。利用元から見える抽象度は、抽象度 (A) とは別の値です。ほかのコンポーネントから参照されている型がなければN/Aです。',
          exposedZone: '利用元から見える型での判定: {zone}',
          exposedWiringIgnored: 'DIコンテナへの登録を担うクラスからの参照は数えていません（--ignore-wiring）。',
          pointLabel: '{name}。I {i}、A {a}、D {d}',
          stackedPointLabel: '同じ座標に{count}コンポーネント。I {i}、A {a}',
          sameCoordinates: '{name} 他{count}件（同じ座標）',
          tooltipMetrics: 'I {i} · A {a} · D {d} · Ca {ca} · Ce {ce} · {count}型',
          typesAndZone: '{count}型 · {zone}',
          componentsSharePoint: '{count}コンポーネントが同じ点にあります',
          containedClasses: '含まれるクラス',
          noClasses: 'クラス宣言は記録されていません。',
          noMatches: '絞り込みに一致するコンポーネントがありません。絞り込みを解除すると全件を表示できます。',
          resultCount: 'プロット対象{total}件中{shown}件を表示',
        },
      };

      const diagnosticMessageKeys = {
        'source.read_failed': 'diagnosticSourceReadFailed',
        'source.invalid_utf8': 'diagnosticSourceInvalidUtf8',
        'source.parse_failed': 'diagnosticSourceParseFailed',
        'source.name_resolution_failed': 'diagnosticSourceNameResolutionFailed',
        'declaration.duplicate_fqcn': 'diagnosticDeclarationDuplicateFqcn',
        'declaration.kind_conflict': 'diagnosticDeclarationKindConflict',
        'analysis.no_types': 'diagnosticAnalysisNoTypes',
        'analysis.single_component_depth': 'diagnosticAnalysisSingleComponentDepth',
        'analysis.single_component_unevaluable': 'diagnosticAnalysisSingleComponentUnevaluable',
      };
      const diagnosticActionKeys = {
        check_permissions: 'actionCheckPermissions',
        exclude_file: 'actionExcludeFile',
        convert_to_utf8: 'actionConvertToUtf8',
        fix_source: 'actionFixSource',
        review_duplicate: 'actionReviewDuplicate',
        review_source_paths: 'actionReviewSourcePaths',
        increase_depth: 'actionIncreaseDepth',
        review_component_boundary: 'actionReviewComponentBoundary',
      };

      const SVG_NS = 'http://www.w3.org/2000/svg';
      const report = JSON.parse(document.getElementById('psap-data').textContent);
      const chart = document.getElementById('ia-chart');
      const pointLayer = document.getElementById('point-layer');
      const projectionLayer = document.getElementById('projection-layer');
      const rows = document.getElementById('component-rows');
      const inspector = document.getElementById('inspector');
      const tooltip = document.getElementById('tooltip');
      const search = document.getElementById('search');
      const zoneFilter = document.getElementById('zone-filter');
      const distanceFilter = document.getElementById('distance-filter');
      const distanceOutput = document.getElementById('distance-output');
      const resultCount = document.getElementById('result-count');
      const language = document.getElementById('language');
      const coveragePanel = document.getElementById('coverage-panel');
      const coverageRatio = document.getElementById('coverage-ratio');
      const coverageDescription = document.getElementById('coverage-description');
      const coverageMeter = document.getElementById('coverage-meter');
      const warningPanel = document.getElementById('warning-panel');
      const warningCount = document.getElementById('warning-count');
      const diagnosticList = document.getElementById('diagnostic-list');
      const warningList = document.getElementById('warning-list');
      const cyclePanel = document.getElementById('cycle-panel');
      const cycleGroups = document.getElementById('cycle-groups');
      const wiringPanel = document.getElementById('wiring-panel');
      const wiringNotice = document.getElementById('wiring-notice');
      const outOfScopePanel = document.getElementById('out-of-scope-panel');
      const outOfScopeSummary = document.getElementById('out-of-scope-summary');
      const outOfScopeGroups = document.getElementById('out-of-scope-groups');
      const outOfScopeComponents = document.getElementById('out-of-scope-components');
      const plot = { left: 70, top: 30, size: 540 };
      // Namespaces shown before the "show all" toggle is used. The payload always
      // carries every namespace, every component and every piece of evidence, so
      // expanding is a pure client-side switch.
      const OUT_OF_SCOPE_PREVIEW_LIMIT = 10;
      const CYCLE_EDGE_LIMIT = 20;
      let locale = 'en';
      let selected = null;
      let selectedGroup = [];
      let outOfScopeExpanded = false;

      const evaluable = report.components.filter((component) => component.metricsEvaluable);
      document.getElementById('summary-components').textContent = String(report.summary.componentCount);
      document.getElementById('summary-plotted').textContent = String(evaluable.length);
      document.getElementById('summary-distance').textContent = report.summary.meanDistance === null ? 'N/A' : report.summary.meanDistance.toFixed(2);
      const summaryCycles = document.getElementById('summary-cycles');
      summaryCycles.textContent = String(report.summary.cycleGroupCount);
      summaryCycles.classList.toggle('has-cycles', report.summary.cycleGroupCount > 0);

      function t(key, values = {}) {
        return messages[locale][key].replace(/\{(\w+)\}/g, (match, name) => Object.hasOwn(values, name) ? String(values[name]) : match);
      }

      function applyLanguage() {
        document.documentElement.lang = locale;
        document.title = t('documentTitle');
        document.querySelectorAll('[data-i18n]').forEach((element) => {
          element.textContent = t(element.dataset.i18n);
        });
        document.querySelectorAll('[data-i18n-placeholder]').forEach((element) => {
          element.setAttribute('placeholder', t(element.dataset.i18nPlaceholder));
        });
        document.querySelectorAll('[data-i18n-aria-label]').forEach((element) => {
          element.setAttribute('aria-label', t(element.dataset.i18nAriaLabel));
        });
        renderCoverage();
        renderDiagnostics();
        update();
        renderOutOfScope();
        renderWiring();
        renderCycles();
        if (selected) renderInspector(selected, selectedGroup);
      }

      function renderCoverage() {
        const coverage = report.fileCoverage;
        coveragePanel.hidden = coverage === null;
        if (coverage === null) return;

        const ratio = coverage.analysisCoverage;
        const ratioLabel = ratio === null ? 'N/A' : `${(ratio * 100).toFixed(2)}%`;
        const formattedCoverage = Object.fromEntries(
          ['discovered', 'selected', 'analyzed', 'excluded', 'skipped']
            .map((key) => [key, Number(coverage[key]).toLocaleString(locale)]),
        );
        coveragePanel.classList.toggle('has-skips', coverage.skipped > 0);
        coverageRatio.textContent = ratioLabel;
        coverageDescription.textContent = t('coverageDescription', formattedCoverage);
        coverageMeter.value = ratio === null ? 0 : ratio;
        coverageMeter.setAttribute('aria-label', t('coverageMeterLabel', { ratio: ratioLabel }));
        ['discovered', 'selected', 'analyzed', 'excluded', 'skipped'].forEach((key) => {
          document.getElementById(`coverage-${key}`).textContent = formattedCoverage[key];
        });
      }

      function diagnosticContext(context) {
        return Object.entries(context || {}).map(([key, value]) => {
          const display = typeof value === 'string' ? value : JSON.stringify(value);
          return `${key}: ${display}`;
        }).join(' · ');
      }

      function renderDiagnostic(diagnostic) {
        const item = document.createElement('article');
        item.className = 'diagnostic-item';

        const reason = document.createElement('div');
        reason.className = 'diagnostic-cell';
        const meta = document.createElement('div');
        meta.className = 'diagnostic-meta';
        const normalizedSeverity = ['info', 'warning', 'error'].includes(diagnostic.severity)
          ? diagnostic.severity
          : 'warning';
        appendTextElement(
          meta,
          'span',
          messages[locale][`severity${normalizedSeverity.charAt(0).toUpperCase()}${normalizedSeverity.slice(1)}`] || diagnostic.severity,
          `diagnostic-severity is-${normalizedSeverity}`,
        );
        appendTextElement(meta, 'code', diagnostic.code, 'diagnostic-code');
        reason.append(meta);
        const messageKey = diagnosticMessageKeys[diagnostic.code];
        appendTextElement(
          reason,
          'p',
          messageKey ? t(messageKey, diagnostic.context || {}) : t('diagnosticUnknown', { code: diagnostic.code }),
          'diagnostic-reason',
        );
        const context = diagnosticContext(diagnostic.context);
        if (context !== '') {
          appendTextElement(reason, 'p', `${t('diagnosticDetails')}: ${context}`, 'diagnostic-context');
        }
        item.append(reason);

        const source = document.createElement('div');
        source.className = 'diagnostic-cell';
        appendTextElement(source, 'span', t('diagnosticLocation'), 'diagnostic-label');
        if (diagnostic.file === null) {
          appendTextElement(source, 'span', t('diagnosticNoLocation'), 'diagnostic-context');
        } else {
          const location = diagnostic.line === null ? diagnostic.file : `${diagnostic.file}:${diagnostic.line}`;
          appendTextElement(source, 'code', location, 'diagnostic-location');
        }
        item.append(source);

        const remedy = document.createElement('div');
        remedy.className = 'diagnostic-cell';
        appendTextElement(remedy, 'span', t('diagnosticAction'), 'diagnostic-label');
        const actions = document.createElement('ul');
        actions.className = 'diagnostic-actions';
        if (!Array.isArray(diagnostic.actions) || diagnostic.actions.length === 0) {
          appendTextElement(actions, 'li', t('diagnosticNoAction'));
        } else {
          diagnostic.actions.forEach((action) => {
            const entry = document.createElement('li');
            const actionKey = diagnosticActionKeys[action];
            appendTextElement(entry, 'span', actionKey ? t(actionKey) : action);
            appendTextElement(entry, 'code', action);
            actions.append(entry);
          });
        }
        remedy.append(actions);
        item.append(remedy);

        diagnosticList.append(item);
      }

      function renderDiagnostics() {
        const diagnostics = Array.isArray(report.diagnostics) ? report.diagnostics : [];
        const warnings = diagnostics.length === 0 && Array.isArray(report.warnings) ? report.warnings : [];
        warningPanel.hidden = diagnostics.length === 0 && warnings.length === 0;
        warningPanel.classList.toggle(
          'has-warning',
          warnings.length > 0 || diagnostics.some((diagnostic) => diagnostic.severity === 'warning' || diagnostic.severity === 'error'),
        );
        warningCount.textContent = String(diagnostics.length || warnings.length);
        diagnosticList.hidden = diagnostics.length === 0;
        warningList.hidden = warnings.length === 0;
        diagnosticList.replaceChildren();
        warningList.replaceChildren();
        diagnostics.forEach(renderDiagnostic);
        warnings.forEach((warning) => appendTextElement(warningList, 'li', warning));
      }

      function svgElement(name, attributes = {}) {
        const element = document.createElementNS(SVG_NS, name);
        Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, String(value)));
        return element;
      }

      function value(value) {
        return value === null ? 'N/A' : Number(value).toFixed(2);
      }

      function zoneName(zone) {
        if (zone === 'pain') return t('painZone');
        if (zone === 'useless') return t('uselessZone');
        return t('mainSequence');
      }

      function kindName(kind) {
        const key = `kind${kind.charAt(0).toUpperCase()}${kind.slice(1)}`;
        return messages[locale][key] || kind;
      }

      function matches(component) {
        const query = search.value.trim().toLocaleLowerCase();
        const zone = zoneFilter.value;
        const minimumDistance = Number(distanceFilter.value);
        const haystack = [component.name, ...component.classes.map((item) => `${item.fqcn} ${item.kind} ${kindName(item.kind)}`)].join(' ').toLocaleLowerCase();
        return component.metricsEvaluable
          && (query === '' || haystack.includes(query))
          && (zone === 'all' || (component.zone || 'none') === zone)
          && component.distance >= minimumDistance;
      }

      function coordinates(component) {
        return {
          x: plot.left + component.instability * plot.size,
          y: plot.top + (1 - component.abstractness) * plot.size,
        };
      }

      function groupAtSameCoordinate(components) {
        const groups = new Map();
        components.forEach((component) => {
          const key = `${component.instability.toFixed(6)}:${component.abstractness.toFixed(6)}`;
          if (!groups.has(key)) groups.set(key, []);
          groups.get(key).push(component);
        });
        return [...groups.values()];
      }

      function marker(group) {
        const component = group[0];
        const { x, y } = coordinates(component);
        const element = svgElement('g', {
          class: `point${selected && group.some((item) => item.name === selected.name) ? ' is-selected' : ''}`,
          'data-zone': component.zone || 'none',
          tabindex: '0',
          role: 'button',
          'aria-label': group.length === 1
            ? t('pointLabel', { name: component.name, i: value(component.instability), a: value(component.abstractness), d: value(component.distance) })
            : t('stackedPointLabel', { count: group.length, i: value(component.instability), a: value(component.abstractness) }),
        });

        element.append(svgElement('circle', { class: 'hit', cx: x, cy: y, r: 17 }));
        if (selected && group.some((item) => item.name === selected.name)) {
          element.append(svgElement('circle', { class: 'halo', cx: x, cy: y, r: 14 }));
        }
        if (component.zone === 'pain') {
          element.append(svgElement('rect', { class: 'mark', x: x - 6, y: y - 6, width: 12, height: 12 }));
        } else if (component.zone === 'useless') {
          element.append(svgElement('polygon', { class: 'mark', points: `${x},${y - 8} ${x + 8},${y} ${x},${y + 8} ${x - 8},${y}` }));
        } else {
          element.append(svgElement('circle', { class: 'mark', cx: x, cy: y, r: 7 }));
        }
        if (group.length > 1) {
          const count = svgElement('text', { class: 'stack-count', x, y: y - 12 });
          count.textContent = String(group.length);
          element.append(count);
        }

        const show = (event) => showTooltip(group, event);
        element.addEventListener('mouseenter', show);
        element.addEventListener('mousemove', show);
        element.addEventListener('mouseleave', hideTooltip);
        element.addEventListener('focus', show);
        element.addEventListener('blur', hideTooltip);
        element.addEventListener('click', () => selectComponent(group[0], group));
        element.addEventListener('keydown', (event) => {
          if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            selectComponent(group[0], group);
          }
          if (event.key === 'Escape') clearSelection();
        });
        return element;
      }

      function showTooltip(group, event) {
        const component = group[0];
        tooltip.querySelector('strong').textContent = group.length === 1 ? component.name : t('sameCoordinates', { name: component.name, count: group.length - 1 });
        tooltip.querySelector('span').textContent = t('tooltipMetrics', {
          i: value(component.instability),
          a: value(component.abstractness),
          d: value(component.distance),
          ca: component.ca,
          ce: component.ce,
          count: component.classCount,
        });
        tooltip.hidden = false;
        let x = event.clientX;
        let y = event.clientY;
        if (!x && event.currentTarget) {
          const box = event.currentTarget.getBoundingClientRect();
          x = box.left + box.width / 2;
          y = box.top;
        }
        const width = tooltip.offsetWidth;
        const height = tooltip.offsetHeight;
        tooltip.style.left = `${Math.max(12, Math.min(window.innerWidth - width - 12, x + 14))}px`;
        tooltip.style.top = `${Math.max(12, Math.min(window.innerHeight - height - 12, y + 14))}px`;
      }

      function hideTooltip() {
        tooltip.hidden = true;
      }

      function renderProjection(component) {
        projectionLayer.replaceChildren();
        if (!component) return;
        const start = coordinates(component);
        const projectedI = Math.max(0, Math.min(1, (component.instability - component.abstractness + 1) / 2));
        const end = {
          x: plot.left + projectedI * plot.size,
          y: plot.top + projectedI * plot.size,
        };
        projectionLayer.append(svgElement('line', { class: 'projection', x1: start.x, y1: start.y, x2: end.x, y2: end.y }));
        const label = svgElement('text', { class: 'projection-label', x: (start.x + end.x) / 2 + 6, y: (start.y + end.y) / 2 - 6 });
        label.textContent = `D ${value(component.distance)}`;
        projectionLayer.append(label);
      }

      function appendTextElement(parent, name, text, className) {
        const element = document.createElement(name);
        if (className) element.className = className;
        element.textContent = text;
        parent.append(element);
        return element;
      }

      function appendMetric(parent, definition) {
        const wrapper = document.createElement('div');
        const tooltipId = `metric-${definition.key}-help`;
        wrapper.tabIndex = 0;
        wrapper.setAttribute('role', 'group');
        wrapper.setAttribute('aria-label', `${t(`${definition.key}Name`)}: ${definition.displayValue}`);
        wrapper.setAttribute('aria-describedby', tooltipId);

        const term = document.createElement('dt');
        appendTextElement(term, 'span', definition.label);

        const tooltip = document.createElement('span');
        tooltip.id = tooltipId;
        tooltip.className = 'metric-definition';
        tooltip.setAttribute('role', 'tooltip');
        appendTextElement(tooltip, 'strong', t(`${definition.key}Name`));
        appendTextElement(tooltip, 'span', t(`${definition.key}Help`));

        term.append(tooltip);
        wrapper.append(term);
        appendTextElement(wrapper, 'dd', definition.displayValue);
        parent.append(wrapper);
      }

      function appendCodeList(parent, values) {
        values.forEach((item, index) => {
          if (index > 0) appendTextElement(parent, 'span', '→', 'cycle-arrow');
          appendTextElement(parent, 'code', item);
        });
      }

      // Dependencies outside the analysis scope. The section is always shown —
      // when nothing was found it says so explicitly, which is itself a result.
      function renderOutOfScope() {
        const outOfScope = report.outOfScopeDependencies;
        const empty = outOfScope.groups.length === 0;
        outOfScopePanel.classList.toggle('is-empty', empty);
        outOfScopeSummary.textContent = empty
          ? t('outOfScopeNone')
          : t('outOfScopeSummary', { classes: outOfScope.dependencyCount, namespaces: outOfScope.groupCount });
        renderOutOfScopeGroups(outOfScope.groups);
        renderOutOfScopeComponents(outOfScope.components);
      }

      function renderOutOfScopeGroups(groups) {
        outOfScopeGroups.replaceChildren();
        if (groups.length === 0) return;

        appendTextElement(outOfScopeGroups, 'h3', t('outOfScopeNamespaceHeading'), 'out-of-scope-subhead');

        const table = document.createElement('table');
        const head = document.createElement('thead');
        const headRow = document.createElement('tr');
        [t('outOfScopeNamespace'), t('outOfScopeClasses'), t('outOfScopeSources')].forEach((label) => {
          appendTextElement(headRow, 'th', label).scope = 'col';
        });
        head.append(headRow);
        table.append(head);

        const body = document.createElement('tbody');
        const visible = outOfScopeExpanded ? groups : groups.slice(0, OUT_OF_SCOPE_PREVIEW_LIMIT);
        visible.forEach((group) => {
          const row = document.createElement('tr');
          appendTextElement(row, 'td', group.namespace);
          appendTextElement(row, 'td', String(group.dependencyCount));
          appendTextElement(row, 'td', String(group.sourceCount));
          body.append(row);
        });
        table.append(body);

        const wrap = document.createElement('div');
        wrap.className = 'out-of-scope-table';
        wrap.append(table);
        outOfScopeGroups.append(wrap);

        if (groups.length <= OUT_OF_SCOPE_PREVIEW_LIMIT) return;
        const toggle = appendTextElement(
          outOfScopeGroups,
          'button',
          outOfScopeExpanded ? t('outOfScopeShowTop', { count: OUT_OF_SCOPE_PREVIEW_LIMIT }) : t('outOfScopeShowAll', { count: groups.length }),
          'out-of-scope-toggle',
        );
        toggle.type = 'button';
        toggle.setAttribute('aria-expanded', outOfScopeExpanded ? 'true' : 'false');
        toggle.addEventListener('click', () => {
          outOfScopeExpanded = !outOfScopeExpanded;
          renderOutOfScopeGroups(groups);
        });
      }

      function renderOutOfScopeComponents(components) {
        outOfScopeComponents.replaceChildren();
        if (components.length === 0) return;

        const heading = document.createElement('div');
        heading.className = 'out-of-scope-components-head';
        appendTextElement(heading, 'h3', t('outOfScopeComponentsHeading'), 'out-of-scope-subhead');
        outOfScopeComponents.append(heading);

        components.forEach((component) => {
          const details = document.createElement('details');
          details.className = 'out-of-scope-component';
          appendTextElement(details, 'summary', t('outOfScopeComponentSummary', {
            name: component.name,
            classes: component.dependencyCount,
            namespaces: component.groupCount,
          }));

          const body = document.createElement('div');
          body.className = 'out-of-scope-body';
          component.groups.forEach((group) => {
            const section = document.createElement('section');
            section.className = 'out-of-scope-group';
            appendTextElement(section, 'h4', group.namespace);
            appendTextElement(section, 'p', t('outOfScopeGroupCounts', {
              classes: group.dependencyCount,
              sources: group.sourceCount,
            }), 'out-of-scope-counts');
            if (group.evidence.length === 0) {
              appendTextElement(section, 'p', t('outOfScopeNoEvidence'), 'out-of-scope-counts');
            } else {
              const evidenceList = document.createElement('ul');
              evidenceList.className = 'out-of-scope-evidence';
              group.evidence.forEach((evidence) => {
                const entry = document.createElement('li');
                appendTextElement(entry, 'code', t('outOfScopeEvidence', {
                  source: evidence.sourceFqcn,
                  target: evidence.targetFqcn,
                  kind: evidence.kind,
                  file: evidence.file,
                  line: evidence.line,
                }));
                evidenceList.append(entry);
              });
              section.append(evidenceList);
            }
            body.append(section);
          });

          details.append(body);
          outOfScopeComponents.append(details);
        });
      }

      function totalWiringCount(edges) {
        return edges.reduce((total, edge) => total + edge.wiringCount, 0);
      }

      function renderWiring() {
        const wiring = report.wiring;
        wiringNotice.hidden = !wiring.ignored;
        wiringNotice.textContent = wiring.ignored
          ? `${t('wiringIgnoredNotice')} ${wiring.ignoredClassDependencyCount}`
          : '';
        wiringPanel.hidden = !wiring.ignored
          && wiring.compositionRoots.length === 0
          && report.cycles.every((cycle) => totalWiringCount(cycle.edges) === 0);
      }

      // Every dependency between members of one cycle. Only counts are shown:
      // the smaller direction is not necessarily the unintended one.
      function renderCycleEdges(parent, edges) {
        if (edges.length === 0) return;
        // Decided from every edge, including the ones cut off by the limit.
        const showsWiring = totalWiringCount(edges) > 0;
        appendTextElement(parent, 'p', `${t('edgesInCycle')} (${edges.length})`, 'cycle-label');

        const table = document.createElement('table');
        const head = document.createElement('thead');
        const headRow = document.createElement('tr');
        ['edgeFrom', 'edgeTo', 'edgeClassDependencies', 'edgeOppositeDirection', 'edgeInRepresentativePath']
          .concat(showsWiring ? ['edgeWiring'] : [])
          .forEach((key) => { appendTextElement(headRow, 'th', t(key)).scope = 'col'; });
        head.append(headRow);
        table.append(head);

        const body = document.createElement('tbody');
        edges.slice(0, CYCLE_EDGE_LIMIT).forEach((edge) => {
          const row = document.createElement('tr');
          appendTextElement(row, 'td', edge.from);
          appendTextElement(row, 'td', edge.to);
          appendTextElement(row, 'td', String(edge.classDependencyCount));
          appendTextElement(row, 'td', String(edge.reverseCount));
          appendTextElement(row, 'td', edge.inRepresentativePath ? t('edgeInRepresentativePathYes') : '');
          if (showsWiring) appendTextElement(row, 'td', String(edge.wiringCount));
          body.append(row);
        });
        table.append(body);

        const wrap = document.createElement('div');
        wrap.className = 'cycle-edges';
        wrap.append(table);
        parent.append(wrap);

        const remaining = edges.length - CYCLE_EDGE_LIMIT;
        if (remaining > 0) {
          appendTextElement(parent, 'p', t('edgesOmitted', { count: remaining }), 'cycle-edges-omitted');
        }
        const omittedWiringCount = totalWiringCount(edges.slice(CYCLE_EDGE_LIMIT));
        if (omittedWiringCount > 0) {
          appendTextElement(parent, 'p', `${t('edgesOmittedWiring')} ${omittedWiringCount}`, 'cycle-edges-omitted');
        }
      }

      function renderCycles() {
        cyclePanel.hidden = report.cycles.length === 0;
        cycleGroups.replaceChildren();
        report.cycles.forEach((cycle, index) => {
          const details = document.createElement('details');
          details.id = `cycle-group-${index}`;
          details.className = 'cycle-group';

          const relation = cycle.namespaceRelation === 'hierarchical'
            ? t('hierarchicalNamespaces')
            : t('peerNamespaces');
          appendTextElement(details, 'summary', t('cycleGroupSummary', {
            number: index + 1,
            count: cycle.componentCount,
            relation,
          }));

          const body = document.createElement('div');
          body.className = 'cycle-body';
          appendTextElement(body, 'p', t('representativePath'), 'cycle-label');
          const path = document.createElement('div');
          path.className = 'cycle-path';
          appendCodeList(path, cycle.representativePath);
          body.append(path);

          appendTextElement(body, 'p', t('involvedComponents'), 'cycle-label');
          const components = document.createElement('div');
          components.className = 'cycle-components';
          cycle.components.forEach((name) => appendTextElement(components, 'code', name));
          body.append(components);

          if (cycle.omittedComponents.length > 0) {
            appendTextElement(body, 'p', t('omittedFromPath'), 'cycle-label');
            const omitted = document.createElement('div');
            omitted.className = 'cycle-components';
            cycle.omittedComponents.forEach((name) => appendTextElement(omitted, 'code', name));
            body.append(omitted);
          }

          if (totalWiringCount(cycle.edges) > 0) {
            appendTextElement(
              body,
              'p',
              t(cycle.wiringOnly ? 'cycleWithoutWiringNone' : 'cycleWithoutWiringRemains'),
              'cycle-wiring',
            );
          }
          renderCycleEdges(body, cycle.edges);

          appendTextElement(body, 'p', t('dependencyEvidence'), 'cycle-label');
          cycle.dependencies.forEach((dependency) => {
            const edge = document.createElement('section');
            edge.className = 'dependency-edge';
            appendTextElement(edge, 'h3', `${dependency.from} → ${dependency.to}`);
            if (dependency.classDependencies.length === 0) {
              appendTextElement(edge, 'p', t('noClassDependencies'), 'class-dependency');
            } else {
              dependency.classDependencies.forEach((classDependency) => {
                const item = document.createElement('div');
                item.className = 'class-dependency';
                appendTextElement(item, 'code', `${classDependency.from} → ${classDependency.to}`);
                if (classDependency.evidence.length === 0) {
                  appendTextElement(item, 'p', t('noSourceEvidence'));
                } else {
                  const evidenceList = document.createElement('ul');
                  evidenceList.className = 'evidence-list';
                  classDependency.evidence.forEach((evidence) => {
                    const entry = document.createElement('li');
                    appendTextElement(entry, 'code', t('evidenceAt', evidence));
                    evidenceList.append(entry);
                  });
                  item.append(evidenceList);
                }
                edge.append(item);
              });
            }
            body.append(edge);
          });

          details.append(body);
          cycleGroups.append(details);
        });
      }

      function focusCycle(index) {
        const details = document.getElementById(`cycle-group-${index}`);
        if (!details) return;
        details.open = true;
        details.scrollIntoView({ behavior: 'smooth', block: 'start' });
        details.querySelector('summary').focus({ preventScroll: true });
      }

      function renderInspector(component, coordinateGroup = [component]) {
        inspector.replaceChildren();
        appendTextElement(inspector, 'p', t('selectedComponent'), 'eyebrow');
        appendTextElement(inspector, 'h2', component.name);
        appendTextElement(inspector, 'p', t('typesAndZone', { count: component.classCount, zone: zoneName(component.zone) }));

        const componentCycles = report.cycles
          .map((cycle, index) => ({ cycle, index }))
          .filter(({ cycle }) => cycle.components.includes(component.name));
        if (componentCycles.length > 0) {
          const notice = document.createElement('div');
          notice.className = 'cycle-notice';
          appendTextElement(
            notice,
            'strong',
            t(componentCycles.length === 1 ? 'componentInCycle' : 'componentInCycles', { count: componentCycles.length }),
          );
          appendTextElement(notice, 'p', t('cycleInspectorText'));
          const button = appendTextElement(notice, 'button', t('showCycleDetails'), 'cycle-link');
          button.type = 'button';
          button.addEventListener('click', () => focusCycle(componentCycles[0].index));
          inspector.append(notice);
        }

        const metrics = document.createElement('dl');
        metrics.className = 'metric-grid';
        [
          { key: 'metricI', label: 'I', displayValue: value(component.instability) },
          { key: 'metricA', label: 'A', displayValue: value(component.abstractness) },
          { key: 'metricD', label: 'D', displayValue: value(component.distance) },
          { key: 'metricCa', label: 'Ca', displayValue: String(component.ca) },
          { key: 'metricCe', label: 'Ce', displayValue: String(component.ce) },
          { key: 'metricTypes', label: t('types'), displayValue: String(component.classCount) },
          {
            key: 'metricExposedTypes',
            label: t('exposedTypes'),
            displayValue: component.exposedTypeCount === null ? 'N/A' : `${component.exposedTypeCount} / ${component.classCount}`,
          },
          { key: 'metricExposedA', label: t('exposedA'), displayValue: value(component.exposedAbstractness) },
          { key: 'metricExposedD', label: t('exposedD'), displayValue: value(component.exposedDistance) },
        ].forEach((definition) => appendMetric(metrics, definition));
        inspector.append(metrics);
        // 0 も値なので、真偽値ではなく null かどうかで見分ける
        if (component.exposedAbstractness !== null) {
          appendTextElement(inspector, 'p', t('exposedZone', { zone: zoneName(component.exposedZone) }), 'exposed-note');
        }
        if (report.wiring.ignored) {
          appendTextElement(inspector, 'p', t('exposedWiringIgnored'), 'exposed-note');
        }

        if (coordinateGroup.length > 1) {
          appendTextElement(inspector, 'h3', t('componentsSharePoint', { count: coordinateGroup.length }), 'class-heading');
          const alternatives = document.createElement('ul');
          alternatives.className = 'coordinate-list';
          coordinateGroup.forEach((item) => {
            const entry = document.createElement('li');
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = item.name;
            button.addEventListener('click', () => selectComponent(item, coordinateGroup));
            entry.append(button);
            alternatives.append(entry);
          });
          inspector.append(alternatives);
        }

        appendTextElement(inspector, 'h3', t('containedClasses'), 'class-heading');
        const list = document.createElement('ul');
        list.className = 'class-list';
        if (component.classes.length === 0) {
          appendTextElement(list, 'li', t('noClasses'));
        } else {
          component.classes.forEach((item) => {
            const entry = document.createElement('li');
            appendTextElement(entry, 'code', item.fqcn);
            appendTextElement(entry, 'span', kindName(item.kind), 'kind');
            list.append(entry);
          });
        }
        inspector.append(list);
      }

      function selectComponent(component, coordinateGroup = [component]) {
        selected = component;
        selectedGroup = coordinateGroup;
        renderInspector(component, coordinateGroup);
        renderProjection(component);
        renderPoints(filteredComponents());
      }

      function clearSelection() {
        selected = null;
        selectedGroup = [];
        projectionLayer.replaceChildren();
        inspector.replaceChildren();
        appendTextElement(inspector, 'p', t('selectedComponent'), 'eyebrow');
        appendTextElement(inspector, 'h2', t('noComponentSelected'));
        appendTextElement(inspector, 'p', t('inspectorEmpty'), 'inspector-empty');
        renderPoints(filteredComponents());
      }

      function filteredComponents() {
        return report.components.filter(matches);
      }

      function renderPoints(components) {
        pointLayer.replaceChildren();
        groupAtSameCoordinate(components).forEach((group) => pointLayer.append(marker(group)));
      }

      function renderRows(components) {
        rows.replaceChildren();
        if (components.length === 0) {
          const row = document.createElement('tr');
          const cell = document.createElement('td');
          cell.colSpan = 8;
          cell.className = 'empty-row';
          cell.textContent = t('noMatches');
          row.append(cell);
          rows.append(row);
          return;
        }
        components.forEach((component) => {
          const row = document.createElement('tr');
          const nameCell = document.createElement('td');
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'component-button';
          button.textContent = component.name;
          button.addEventListener('click', () => selectComponent(component));
          nameCell.append(button);
          row.append(nameCell);
          [component.classCount, component.ca, component.ce, value(component.instability), value(component.abstractness), value(component.distance), zoneName(component.zone)].forEach((metric) => {
            appendTextElement(row, 'td', String(metric));
          });
          rows.append(row);
        });
      }

      function update() {
        hideTooltip();
        distanceOutput.textContent = Number(distanceFilter.value).toFixed(2);
        const components = filteredComponents();
        resultCount.textContent = t('resultCount', { shown: components.length, total: evaluable.length });
        renderPoints(components);
        renderRows(components);
        if (selected && !components.some((component) => component.name === selected.name)) clearSelection();
      }

      search.addEventListener('input', update);
      zoneFilter.addEventListener('change', update);
      distanceFilter.addEventListener('input', update);
      language.addEventListener('change', () => {
        locale = language.value;
        applyLanguage();
      });
      // Embedded mode: inside another page (the portal iframe), the host
      // provides the masthead and language selector, so hide ours and follow
      // the host's locale sent via postMessage.
      if (window.self !== window.top) {
        document.body.classList.add('embedded');
        window.addEventListener('message', (event) => {
          const data = event.data;
          if (data && data.type === 'psap:set-locale' && Object.hasOwn(messages, data.locale)) {
            locale = data.locale;
            language.value = data.locale;
            applyLanguage();
          }
        });
      }
      document.getElementById('reset').addEventListener('click', () => {
        search.value = '';
        zoneFilter.value = 'all';
        distanceFilter.value = '0';
        update();
        search.focus();
      });
      chart.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') clearSelection();
      });

      applyLanguage();
    })();
  </script>
</body>
</html>
HTML);
    }

    /**
     * @return array{
     *     summary: array{componentCount: int, meanDistance: float|null, cycleGroupCount: int},
     *     fileCoverage: array{discovered: int, selected: int, analyzed: int, excluded: int, skipped: int, analysisCoverage: float|null}|null,
     *     warnings: list<string>,
     *     diagnostics: list<array{
     *         code: string,
     *         severity: string,
     *         file: string|null,
     *         line: int|null,
     *         context: object,
     *         actions: list<string>
     *     }>,
     *     components: list<array{
     *         name: string,
     *         classCount: int,
     *         metricsEvaluable: bool,
     *         ca: int|null,
     *         ce: int|null,
     *         instability: float|null,
     *         abstractness: float,
     *         distance: float|null,
     *         zone: 'pain'|'useless'|null,
     *         exposedTypeCount: int|null,
     *         exposedAbstractness: float|null,
     *         exposedDistance: float|null,
     *         exposedZone: 'pain'|'useless'|null,
     *         classes: list<array{fqcn: string, kind: string}>
     *     }>,
     *     outOfScopeDependencies: array{
     *         dependencyCount: int,
     *         groupCount: int,
     *         groups: list<array{namespace: string, dependencyCount: int, sourceCount: int, targets: list<string>}>,
     *         components: list<array{
     *             name: string,
     *             dependencyCount: int,
     *             groupCount: int,
     *             groups: list<array{
     *                 namespace: string,
     *                 dependencyCount: int,
     *                 sourceCount: int,
     *                 targets: list<string>,
     *                 sources: list<string>,
     *                 evidence: list<array{sourceFqcn: string, targetFqcn: string, kind: string, file: string, line: int}>,
     *             }>,
     *         }>,
     *     },
     *     cycles: list<array{
     *         components: list<string>,
     *         componentCount: int,
     *         namespaceRelation: 'hierarchical'|'peer',
     *         representativePath: list<string>,
     *         omittedComponents: list<string>,
     *         dependencies: list<array{
     *             from: string,
     *             to: string,
     *             classDependencies: list<array{
     *                 from: string,
     *                 to: string,
     *                 evidence: list<array{kind: string, file: string, line: int}>
     *             }>
     *         }>,
     *         edges: list<CycleEdge>,
     *         wiringOnly: bool
     *     }>,
     *     wiring: WiringSummary
     * }
     */
    private function payload(ReportData $data): array
    {
        $coverageRatio = $data->analysisCoverage?->ratio();

        return [
            'summary' => [
                'componentCount' => count($data->componentMetrics),
                'meanDistance' => $data->summary->meanDistance === null ? null : round($data->summary->meanDistance, 4),
                'cycleGroupCount' => count($data->cycles),
            ],
            'fileCoverage' => $data->analysisCoverage === null ? null : [
                'discovered' => $data->analysisCoverage->discovered,
                'selected' => $data->analysisCoverage->selected,
                'analyzed' => $data->analysisCoverage->analyzed,
                'excluded' => $data->analysisCoverage->excluded,
                'skipped' => $data->analysisCoverage->skipped,
                'analysisCoverage' => $coverageRatio === null
                    ? null
                    : round($coverageRatio, 4),
            ],
            'warnings' => $data->warnings,
            'diagnostics' => array_map(
                static fn (Diagnostic $diagnostic): array => [
                    'code' => $diagnostic->code->value,
                    'severity' => $diagnostic->severity->value,
                    'file' => $diagnostic->file,
                    'line' => $diagnostic->line,
                    'context' => (object) $diagnostic->context,
                    'actions' => array_map(
                        static fn (DiagnosticAction $action): string => $action->value,
                        $diagnostic->actions,
                    ),
                ],
                $data->diagnostics,
            ),
            'components' => array_map($this->componentPayload(...), $data->componentMetrics),
            // JSON レポートと同形（同じ値オブジェクトのシリアライズ）。全量を渡し、
            // 上位10件の初期表示や展開はクライアント側で出し分ける。
            'outOfScopeDependencies' => $data->outOfScopeDependencies->jsonSerialize(),
            'cycles' => $data->cycleGroups(),
            'wiring' => $data->wiringSummary(),
        ];
    }

    /**
     * @return array{
     *     name: string,
     *     classCount: int,
     *     metricsEvaluable: bool,
     *     ca: int|null,
     *     ce: int|null,
     *     instability: float|null,
     *     abstractness: float,
     *     distance: float|null,
     *     zone: 'pain'|'useless'|null,
     *     exposedTypeCount: int|null,
     *     exposedAbstractness: float|null,
     *     exposedDistance: float|null,
     *     exposedZone: 'pain'|'useless'|null,
     *     classes: list<array{fqcn: string, kind: string}>
     * }
     */
    private function componentPayload(ComponentMetrics $metrics): array
    {
        $evaluable = $metrics->dependencyMetricsEvaluable;

        return [
            'name' => $metrics->component->name,
            'classCount' => count($metrics->component->classInfos),
            'metricsEvaluable' => $evaluable,
            'ca' => $evaluable ? $metrics->ca : null,
            'ce' => $evaluable ? $metrics->ce : null,
            'instability' => $evaluable ? round($metrics->instability, 4) : null,
            'abstractness' => round($metrics->abstractness, 4),
            'distance' => $evaluable ? round($metrics->distance, 4) : null,
            'zone' => match ($metrics->zone) {
                Zone::Pain => 'pain',
                Zone::Useless => 'useless',
                Zone::None => null,
            },
            'exposedTypeCount' => $evaluable ? $metrics->exposedTypeCount : null,
            'exposedAbstractness' => $metrics->exposedAbstractness === null ? null : round($metrics->exposedAbstractness, 4),
            'exposedDistance' => $metrics->exposedDistance === null ? null : round($metrics->exposedDistance, 4),
            'exposedZone' => match ($metrics->exposedZone) {
                Zone::Pain => 'pain',
                Zone::Useless => 'useless',
                Zone::None, null => null,
            },
            'classes' => array_map(
                static fn ($classInfo): array => [
                    'fqcn' => $classInfo->fqcn,
                    'kind' => $classInfo->kind->label(),
                ],
                $metrics->component->classInfos,
            ),
        ];
    }
}
