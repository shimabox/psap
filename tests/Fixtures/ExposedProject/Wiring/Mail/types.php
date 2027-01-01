<?php

declare(strict_types=1);

namespace Fixture\Exposed\Wiring\Mail;

// 具象クラスが、DIコンテナへの登録を担うクラスからだけ参照される場合の確認用フィクスチャ
interface Mailer
{
}

final class SmtpMailer implements Mailer
{
}

final class LogMailer implements Mailer
{
}
