<?php
// あおぞら台教室LP 無料体験レッスン申込フォームの送信処理（結果をJSONで返す）

mb_language('uni'); // UTF-8で送信（「髙」「﨑」などの文字化け防止）
mb_internal_encoding('UTF-8');
header('Content-Type: application/json; charset=UTF-8');

// 教室側の受信先 兼 送信元
const ADMIN_EMAIL = 'taiken@example.com';

// index.html の child_age の選択肢と揃える
const AGES = ['0歳', '1歳', '2歳', '3歳', '4歳', '5歳', '6歳', '妊娠中'];

function respond(int $status, bool $ok): void
{
    http_response_code($status);
    echo json_encode(['ok' => $ok]);
    exit;
}

function post(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

// 申込内容をスプレッドシートに記録する。失敗しても申込みは止めない
function saveToSheet(array $data): bool
{
    $file = __DIR__ . '/sheet-config.php';
    $config = is_file($file) ? require $file : [];
    if (empty($config['url']) || empty($config['secret'])) {
        error_log('sheet: sheet-config.php is not set');
        return false;
    }

    $ch = curl_init($config['url']);
    curl_setopt_array($ch, [
        CURLOPT_POSTFIELDS     => http_build_query($data + ['secret' => $config['secret']]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true, // Apps Scriptは結果を別URLで返す
        CURLOPT_TIMEOUT        => 10,
    ]);
    $res = curl_exec($ch);
    if ($res === false) {
        error_log('sheet: ' . curl_error($ch));
    }
    curl_close($ch);

    $json = json_decode((string) $res, true);
    return ($json['ok'] ?? false) === true;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, false);
}

// ボット対策の隠し項目。人間の送信では常に空
if (post('website') !== '') {
    respond(200, false);
}

$name    = preg_replace('/[\r\n]+/', ' ', post('parent_name'));
$age     = post('child_age');
// 全角で入力された電話番号は半角に揃える
$tel     = str_replace(['ー', '−', '―', '‐', '–'], '-', mb_convert_kana(post('tel'), 'as'));
$email   = post('email');
$message = post('message');

if ($name === '' || mb_strlen($name) > 50
    || !in_array($age, AGES, true)
    || !preg_match('/\A[0-9+() -]{10,20}\z/', $tel)
    || !filter_var($email, FILTER_VALIDATE_EMAIL)
    || mb_strlen($message) > 2000
) {
    respond(422, false);
}

// メールが届かない場合の控えになるよう、メールより先に記録する
$saved = saveToSheet([
    'name'    => $name,
    'age'     => $age,
    'tel'     => $tel,
    'email'   => $email,
    'message' => $message,
]);

$from = 'From: ' . mb_encode_mimeheader('ひだまり式 あおぞら台教室', 'UTF-8', 'B') . ' <' . ADMIN_EMAIL . ">\r\n";
$opt  = '-f' . ADMIN_EMAIL; // エラーメールの戻り先

// 教室宛て（そのまま返信すると申込者に届く）
$adminBody = <<<EOM
あおぞら台教室LPから無料体験レッスンのお申し込みがありました。
体験日程の確認をお願いします。

【 保護者さまのお名前 】
{$name}

【 お子さまの年齢 】
{$age}

【 電話番号 】
{$tel}

【 メールアドレス 】
{$email}

【 ご質問など 】
{$message}
EOM;

if (!$saved) {
    $adminBody .= "\n\n※スプレッドシートへの記録を確認できませんでした。シートを確認し、なければ追記してください。";
}

$sent = mb_send_mail(
    ADMIN_EMAIL,
    '【あおぞら台LP】無料体験レッスンのお申し込み',
    $adminBody,
    $from . "Reply-To: {$email}",
    $opt
);
if (!$sent) {
    respond(500, false);
}

// 申込者宛ての自動返信（迷惑メールの踏み台にされないよう、自由記入欄は載せない）
$replyBody = <<<EOM
{$name} 様

【本メールはお申し込み確認用の自動送信です】

このたびは、ひだまり式 あおぞら台教室の無料体験レッスンにお申し込みいただき、
ありがとうございます。
教室より体験日程のご連絡をいたします。

===================================================

ひだまり式 あおぞら台教室
【教室所在地】〇〇県〇〇市あおぞら台1-2-3
【HP】 https://school.example.com/

-運営会社-
　株式会社サンプル
　https://example.com/

EOM;

mb_send_mail(
    $email,
    '無料体験レッスンのお申し込みありがとうございます｜ひだまり式 あおぞら台教室',
    $replyBody,
    $from . 'Reply-To: ' . ADMIN_EMAIL,
    $opt
);

respond(200, true);
