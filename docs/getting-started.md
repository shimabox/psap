# 導入と基本操作

## Docker

GHCR (GitHub Container Registry) からイメージを取得します。

```bash
docker pull ghcr.io/shimabox/psap:latest
docker tag ghcr.io/shimabox/psap:latest psap
```

バージョンを固定したい場合は`latest`の代わりにタグ（例: `0.1.2`）を指定します。

```bash
docker pull ghcr.io/shimabox/psap:0.1.2
docker tag ghcr.io/shimabox/psap:0.1.2 psap
```

新しいバージョンに更新する場合は、`docker pull`で最新イメージを取得し、`docker tag`を実行し直します（`docker tag`はスナップショットのため、`pull`だけではローカルの`psap`タグは更新されません）。

```bash
docker pull ghcr.io/shimabox/psap:latest
docker tag ghcr.io/shimabox/psap:latest psap
```

<details>
<summary>ソースからビルドしたい場合</summary>

リポジトリを取得し、配布用イメージをビルドします。

```bash
git clone https://github.com/shimabox/psap.git
docker build -t psap --target dist -f psap/docker/Dockerfile psap
```

更新する場合はソースを取得し直してから再ビルドします。

```bash
git -C psap pull
docker build -t psap --target dist -f psap/docker/Dockerfile psap
```

</details>

解析対象のPHPプロジェクトへ移動して実行します。

```bash
docker run --rm -v "$PWD":/workdir psap analyze src/
```

### Dockerで解析対象と出力先を指定する

Dockerでは、ホスト側のディレクトリをコンテナ内のパスへ割り当てます。次のコマンドでは、現在のディレクトリをコンテナ内の`/workdir`として見せています。

```bash
docker run --rm \
  -v "$PWD":/workdir \
  psap \
  analyze src/ \
  --format markdown \
  --output psap-report.md
```

各指定の意味は次のとおりです。

| 指定 | 意味 |
|---|---|
| `"$PWD"` | コマンドを実行しているホスト側のディレクトリ |
| `/workdir` | そのディレクトリをコンテナ内で参照するためのパス |
| `psap` | 実行するDockerイメージ名。解析対象のパスではない |
| `analyze src/` | コンテナ内の`/workdir/src/`を解析する |
| `--output psap-report.md` | コンテナ内の`/workdir/psap-report.md`へ出力する |

psapイメージの作業ディレクトリは`/workdir`です。そのため、`src/`や`psap-report.md`のような相対パスは`/workdir`を基準に解決されます。`/workdir`は`"$PWD"`からマウントされているため、結果はホスト側の`$PWD/psap-report.md`に残ります。

たとえば、ホスト側のプロジェクトが`/path/to/project`にある場合は、次の対応になります。

| ホスト側 | コンテナ内 |
|---|---|
| `/path/to/project` | `/workdir` |
| `/path/to/project/src` | `/workdir/src` |
| `/path/to/project/psap-report.md` | `/workdir/psap-report.md` |

#### `/path/to/dir`全体を解析する

現在いるディレクトリに関係なく、解析したい場所を絶対パスで指定できます。

```bash
docker run --rm \
  -v "/path/to/dir":/workdir \
  psap \
  analyze . \
  --format markdown \
  --output psap-report.md
```

`analyze .`は、マウント先の`/workdir`全体を解析します。結果はホスト側の`/path/to/dir/psap-report.md`へ出力されます。

プロジェクト全体ではなく`/path/to/project/src`だけを解析する場合は、プロジェクトをマウントして`analyze src/`を指定します。

```bash
docker run --rm \
  -v "/path/to/project":/workdir \
  psap \
  analyze src/ \
  --format html \
  --output psap-report.html
```

#### 出力先を別のディレクトリにする

解析対象と出力先を別々にマウントします。解析対象を`:ro`で読み取り専用にすると、psapがソースディレクトリへ書き込まないことも明示できます。

```bash
mkdir -p "/path/to/reports"
docker run --rm \
  -v "/path/to/dir":/target:ro \
  -v "/path/to/reports":/reports \
  psap \
  analyze /target \
  --format markdown \
  --output /reports/psap-report.md
```

この場合の対応は次のとおりです。

| 用途 | ホスト側 | コンテナ内 |
|---|---|---|
| 解析対象 | `/path/to/dir` | `/target` |
| 出力先 | `/path/to/reports` | `/reports` |
| 生成されるファイル | `/path/to/reports/psap-report.md` | `/reports/psap-report.md` |

`--output`で指定したコンテナ内の場所がホスト側へマウントされていない場合、`docker run --rm`の終了時に生成ファイルもコンテナと一緒に削除されます。結果を残すには、上記の`/workdir`または`/reports`のように、出力先を必ずホスト側のディレクトリへマウントしてください。

### 複数のディレクトリを解析する

複数のディレクトリをまとめて解析できます。

```bash
docker run --rm -v "$PWD":/workdir psap \
  analyze src/ packages/ --depth 3 --exclude 'Generated/*' --exclude '*/Tests/*'
```

## PHAR

[最新リリース](https://github.com/shimabox/psap/releases/latest)からpsap.pharをダウンロードして実行します。

```bash
curl -sSLO https://github.com/shimabox/psap/releases/latest/download/psap.phar
php psap.phar analyze src/
```

リポジトリ内でビルドする場合は`make phar`を実行します。

## Composer

解析対象プロジェクトのオートローダーは使わないため、グローバルに入れて構いません。

```bash
composer global require shimabox/psap
psap analyze src/
```

`psap`が見つからない場合は`composer global config bin-dir --absolute`が示すディレクトリを`PATH`へ追加します。

プロジェクトの開発依存として入れることもできます。

```bash
composer require --dev shimabox/psap
vendor/bin/psap analyze src/
```

PHP 8.3以降が必要です。

## コマンド

```text
psap analyze <paths>... [options]
```

| オプション | 内容 | 初期値 |
|---|---|---|
| `--depth` | 名前空間を束ねる深さ。`auto`または1以上の整数 | `auto` |
| `--format` | `text`、`json`、`markdown`、`html`、`mermaid`、`plantuml`、`portal` | `text` |
| `--output` | 出力先ファイル | 標準出力 |
| `--exclude` | fnmatch形式の除外パターン。複数指定可 | なし |
| `--threshold` | Dが指定値を超えた場合に失敗 | なし |
| `--fail-on-cycle` | 循環依存が見つかった場合に失敗 | 無効 |
| `--generate-cycle-baseline` | 現在の循環をベースラインへ保存 | なし |
| `--cycle-baseline` | ベースラインと循環を比較 | なし |
| `--ignore-wiring` | DIコンテナへの登録を担うクラス（Laravelの`ServiceProvider`など）からの依存を、循環の検出と、利用元から見える抽象度から除く | 無効 |
| `--composition-root` | DIコンテナへの登録を担うクラスとして扱う型のFQCN。継承するクラスも含む。複数指定可 | なし |
| `--enum-base` | クラスで作ったenumの基底クラスとして扱う型のFQCN。継承するクラスも含む。複数指定可 | なし |
| `--no-docblock` | docblockからの依存抽出を無効化 | 無効 |
| `--memory-limit` | 解析に使うメモリの上限。`512M`、`2G`など。無制限は`--memory-limit=-1` | 2G未満なら2Gまで引き上げ |

`--depth`はファイル探索の深さではなく、名前空間を束ねる階層です。`--depth auto`は共通名前空間の次の階層を選びます。まずは`auto`を使い、解析結果が1コンポーネントになる場合や、独立した責務が同じコンポーネントにまとまる場合に1段ずつ増やしてください。depthを増やすと内部依存が見える一方、コンポーネント数、計算量、レポートサイズも増える可能性があります。詳しい選び方と性能特性は[解析内容と出力形式](analysis.md#名前空間深度の選び方)を参照してください。

`--composition-root`の値は、シェルで`\`が消えないように引用符で囲みます。

```bash
psap analyze src/ --ignore-wiring --composition-root 'App\Support\BaseProvider'
```

`--composition-root`だけでは、循環の検出は変わりません。対象になるクラスと表示の内容は[DIコンテナへの登録を担うクラスからの依存](analysis.md#diコンテナへの登録を担うクラスからの依存)を参照してください。

`--memory-limit`を省略すると、PHPの`memory_limit`が2G未満の場合だけ2Gまで引き上げます。2G以上か無制限なら変えません。値を指定した場合は、今の設定より小さくてもその値を使います。PHP 8.5以降の`max_memory_limit`で制限されている場合は、その値までしか上がりません（無制限の指定も同じです）。32ビット版のPHPでは、`2G`の代わりに`2147483647`が上限になります。無制限にするときは`--memory-limit=-1`と`=`でつないでください。空白で区切った`--memory-limit -1`は使えません。

終了コードは、成功が`0`、閾値や循環の違反が`1`、入力エラーが`2`です。解析中にメモリの上限へ達した場合は`255`で終了し、上限の増やし方と解析対象の減らし方を標準エラーへ表示します。

Dockerの`-m`などで決めたコンテナの上限を超えた場合は、コンテナごと止められるため終了コードが`137`になり、この案内は表示されません。コンテナに割り当てるメモリを増やすか、`--exclude`で解析対象を減らしてください。

PHPの`memory_hard_limit_percent`（8.3.36、8.4.27、8.5.12以降）で決まる上限を超えた場合も、PHPがその場で終了するため終了コードは`137`になり、この案内は表示されません。この上限は`memory_limit`をもとに決まるので、`--memory-limit`を増やすと一緒に上がります。

## 入力ファイルの文字コード

PHPソースはUTF-8として解析します。UTF-8として解釈できないファイルは、クラス名などの識別子を誤って変換しないようにスキップし、対象パス、不正なバイト列を含む最初の行番号、対処方法を標準エラーへ表示します。text、Markdown、JSON、HTML形式ではレポート内の診断欄にも記録されます。

警告されたファイルはUTF-8へ変換するか、アプリケーションのクラス構造を見るうえで不要なfixtureや生成データであれば`--exclude`で解析対象から除外してください。

## ファイルへの出力

```bash
psap analyze src/ --format text --output report.txt
psap analyze src/ --format json --output report.json
psap analyze src/ --format markdown --output report.md
psap analyze src/ --format html --output report.html
psap analyze src/ --format mermaid --output report.mmd
psap analyze src/ --format plantuml --output report.puml
psap analyze src/ --format portal --output psap-portal.html
```

`report.html`は外部アセットを必要としないため、そのままブラウザで開けます。点を選ぶと、名前空間コンポーネントの指標と所属クラスを確認できます。

`portal`は、サマリー・インタラクティブI/Aグラフ・Mermaid図・循環詳細・図ソースを1つの自己完結HTMLにまとめた入口です。標準名は`psap-portal.html`を推奨します。Diagramsタブの`quadrantChart`と依存フローチャートは同梱したMermaidがブラウザ内で描画し、`+`/`−`/Resetボタン・Ctrl/Cmd+スクロール・ドラッグで拡大・移動できます。SourcesタブからはMermaid（`.mmd`）・PlantUML（`.puml`）の図ソースとMarkdownレポート（`psap-report.md`）をコピー・ダウンロードできます。解析結果もMermaidも1ファイルに収まるため外部通信は発生せず、出力サイズは`html`より大きく+3.5MB前後になります。依存フローチャートのエッジ数が500を超える場合は、ブラウザ内描画を省略してソース表示へフォールバックします。

```bash
docker run --rm -v "$PWD":/workdir psap \
  analyze src/ --format portal --output psap-portal.html
```

PlantUMLからPNGまで生成する場合は、PlantUML、Java、Graphviz、CJKフォントを含むイメージを使います。

```bash
docker build -t psap:plantuml --target dist-plantuml -f docker/Dockerfile .
docker run --rm -v "$PWD":/workdir psap:plantuml analyze-png src/ --depth 2
```

カレントディレクトリに`psap-report.png`が作成されます。
