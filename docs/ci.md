# CIでの利用

## 循環ベースライン

既存の循環を許容し、新しく発生した循環だけをCIで失敗させられます。

最初に現在の循環を保存します。

```bash
psap analyze src/ --generate-cycle-baseline psap-baseline.json
```

CIではベースラインと比較します。ベースラインにない循環があると終了コード`1`を返します。

```bash
psap analyze src/ --cycle-baseline psap-baseline.json --fail-on-cycle
```

ベースラインには循環のメンバー、名前空間深度、docblock設定、除外パターンを保存します。比較時の解析条件が一致しない場合は入力エラーになります。解消した循環もtext、JSON、Markdownの比較結果へ出力します。

`--ignore-wiring`を付けて保存したときだけ、そのこと（`ignoreWiring`）と`--composition-root`の指定（`compositionRoots`）も保存します。比較時も同じオプションを付けてください。食い違うと入力エラーになります。0.1.8以前のpsapは`ignoreWiring`を無視するため、比較の結果が変わることがあります。ベースラインを作ったときと同じ版のpsapで比較してください。

既定の`--depth auto`は、名前空間が増えると選ぶ深度が変わることがあります。CIで使うときは、`--depth 2`のように、保存時と比較時に同じ深度を指定してください（[深度の選び方](analysis.md#名前空間深度の選び方)）。

## GitHub Actions

作成した`psap-baseline.json`をリポジトリにコミットしておきます。

```yaml
name: psap
on: [pull_request]

jobs:
  metrics:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - run: git clone --depth 1 https://github.com/shimabox/psap.git /tmp/psap
      - run: docker build -t psap --target dist -f /tmp/psap/docker/Dockerfile /tmp/psap
      - run: docker run --rm -v "$PWD":/workdir psap analyze src/ --cycle-baseline psap-baseline.json --fail-on-cycle
```

MarkdownレポートをArtifactとして保存すれば、失敗した解析結果を生成AIへ渡して調査できます。

## Dの閾値

Dが閾値を超えるコンポーネントがあると終了コード`1`を返します。閾値とちょうど同じ値は超過になりません。

```bash
psap analyze src/ --threshold 0.6
```

小さな共通部品が当たりやすいので注意してください。当たった場所は、コードを読んで直すかどうかを判断します。
