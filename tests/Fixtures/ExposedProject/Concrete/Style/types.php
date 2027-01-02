<?php

declare(strict_types=1);

namespace Fixture\Exposed\Concrete\Style;

// インターフェイスが多くても、外からは具象クラスだけが参照される場合の確認用フィクスチャ
interface Renderable
{
}

interface Themeable
{
}

final class Stylesheet implements Renderable, Themeable
{
}
