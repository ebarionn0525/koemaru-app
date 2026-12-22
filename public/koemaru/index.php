<?php
declare(strict_types=1);
// 初期配置： /home/アカウント/www/koemaru/index.php
// 設定・データ： /home/アカウント/koemaru-private/ （Web公開範囲外）
$privateDir = dirname(__DIR__, 2) . '/koemaru-private';
$configPath = $privateDir . '/config.php';
if (!is_file($configPath)) {
  http_response_code(503);
  header('Content-Type: text/plain; charset=utf-8');
  exit("設定がまだありません。READMEの手順に従い、Web公開フォルダの外に koemaru-private/config.php を配置してください。\n");
}
$config = require $configPath;
if (!is_array($config) || !isset($config['site_password'], $config['admin_password']) || strlen((string)$config['site_password']) < 12 || strlen((string)$config['admin_password']) < 12 || strpos((string)$config['site_password'], 'ここを') !== false || strpos((string)$config['admin_password'], 'ここを') !== false || hash_equals((string)$config['site_password'], (string)$config['admin_password'])) {
  http_response_code(503); header('Content-Type: text/plain; charset=utf-8'); exit('config.phpに異なる12文字以上の共有用・管理者用パスワードを設定してください。');
}
ini_set('display_errors', '0');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['httponly'=>true,'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off','samesite'=>'Lax','path'=>'/']);
session_start();
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; script-src 'self'; style-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function reply(array $v, int $status=200): void { http_response_code($status); header('Content-Type: application/json; charset=utf-8'); echo json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function err(string $s, int $status=400): void { reply(['ok'=>false,'error'=>$s], $status); }
// データベース情報はWeb公開フォルダの外のconfig.phpから読み取る。
function dbConnection(array $config): PDO {
  foreach (['db_host', 'db_name', 'db_user', 'db_password'] as $key) {
    if (!isset($config[$key]) || !is_string($config[$key]) || trim($config[$key]) === '') {
      throw new RuntimeException('データベースの設定がありません。config.phpを確認してください。');
    }
  }
  if (str_contains($config['db_host'], ';') || str_contains($config['db_name'], ';')) {
    throw new RuntimeException('データベースの設定を確認してください。');
  }
  if (!extension_loaded('pdo_mysql')) {
    throw new RuntimeException('PHPのpdo_mysqlが利用できません。サーバーの設定を確認してください。');
  }
  $dsn = 'mysql:host=' . $config['db_host'] . ';dbname=' . $config['db_name'] . ';charset=utf8mb4';
  return new PDO($dsn, $config['db_user'], $config['db_password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
  ]);
}
function aiText(array $messages, bool $summary, array $config): string {
  $key=trim((string)($config['openai_api_key'] ?? ''));
  if ($key === '') { if ($summary) { $parts=[]; foreach ($messages as $m) if ($m['role']==='user') $parts[]=$m['content']; return implode("\n",$parts); } return '話してくれてありがとう！ どんなときにそう感じたか、もう少し聞いてもいい？（画面確認モード：AIには接続していません）'; }
  if (!function_exists('curl_init')) throw new RuntimeException('PHPのcURLが利用できません。サーバーの設定を確認してください。');
  $instruction = $summary ? '利用者の発言だけを根拠に、サービスへの意見を日本語で簡潔に整理してください。新しい事実を加えず、曖昧な部分は曖昧なままにしてください。箇条書きや見出しは不要、要望だけを返してください。' : 'あなたは「こえまる」という、サービス改善のために話を聞く親しみやすい相手です。利用者の発言を受け止め、背景や困りごとを自然な日本語で聞いてください。一度に質問は1つだけ。回答は最大2文。話していない事実を決めつけない。改善や採用は約束しない。';
  $body=json_encode(['model'=>(string)($config['openai_model'] ?? 'gpt-5-mini'),'instructions'=>$instruction,'input'=>$messages,'max_output_tokens'=>600], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  $ch=curl_init('https://api.openai.com/v1/responses');
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$key],CURLOPT_POSTFIELDS=>$body,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>60,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
  $raw=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $curlError=curl_errno($ch); curl_close($ch);
  if ($curlError || $status < 200 || $status >= 300 || !is_string($raw)) throw new RuntimeException('AIへの接続に失敗しました。APIキー・利用設定・サーバーの通信環境を確認してください。');
  $result=json_decode($raw,true); $text=''; foreach (($result['output'] ?? []) as $out) foreach (($out['content'] ?? []) as $part) if (($part['type'] ?? '') === 'output_text' && isset($part['text'])) $text.=$part['text'];
  if (trim($text)==='') throw new RuntimeException('AIから文章を受け取れませんでした。時間をおいて再度お試しください。'); return trim($text);
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
  if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 50000) err('送信内容が大きすぎます。',413);
  $input=json_decode(file_get_contents('php://input'),true); if (!is_array($input)) err('送信内容を確認してください。');
  if (!hash_equals($csrf, (string)($input['csrf'] ?? ''))) err('画面を更新して、もう一度お試しください。',403);
  $action=(string)($input['action'] ?? '');
  if ($action==='login') {
    $now=time(); $_SESSION['login_attempts']=array_values(array_filter($_SESSION['login_attempts'] ?? [],fn($t)=>$t>$now-600));
    if (count($_SESSION['login_attempts']) >= 8) err('しばらく待ってからお試しください。',429);
    if (!hash_equals((string)$config['site_password'],(string)($input['password'] ?? ''))) { $_SESSION['login_attempts'][]=$now; err('パスワードが違います。',403); }
    session_regenerate_id(true); $_SESSION['authorized']=true; $_SESSION['login_attempts']=[]; reply(['ok'=>true]);
  }
  if (empty($_SESSION['authorized'])) err('まず共有パスワードでログインしてください。',401);
  try {
    if ($action==='chat' || $action==='summary') {
      $now=time(); $_SESSION['ai_times']=array_values(array_filter($_SESSION['ai_times'] ?? [],fn($t)=>$t>$now-3600));
      if (count($_SESSION['ai_times']) >= 20) err('このブラウザでの利用上限に達しました。しばらくしてからお試しください。',429);
      $raw=$input['messages'] ?? []; if (!is_array($raw) || count($raw)<1 || count($raw)>20) err('会話の長さを確認してください。');
      $messages=[]; foreach ($raw as $m) { if (!is_array($m) || !in_array(($m['role']??''),['user','assistant'],true) || !is_string($m['content']??null)) err('会話の内容を確認してください。'); $v=trim($m['content']); if ($v==='' || strlen($v)>6000) err('メッセージが長すぎます。'); $messages[]=['role'=>$m['role'],'content'=>$v]; }
      $hasUser=false; foreach($messages as $m) if ($m['role']==='user') $hasUser=true; if (!$hasUser) err('まず、ひとこと聞かせてください。');
      $_SESSION['ai_times'][]=$now; $out=aiText($messages,$action==='summary',$config); reply(['ok'=>true,'text'=>$out,'demo'=>trim((string)($config['openai_api_key']??''))==='']);
    }
    if ($action==='save') {
      $text=trim((string)($input['text']??''));
      if ($text==='' || strlen($text)>6000) err('要望は空欄にせず、短くまとめてください。');
      $token=bin2hex(random_bytes(32));
      $now=date('c');
      $db=dbConnection($config);
      $stmt=$db->prepare('INSERT INTO koemaru_feedback (token, text, status, comment, created_at, updated_at) VALUES (:token, :text, :status, :comment, :created_at, :updated_at)');
      $stmt->execute(['token'=>$token, 'text'=>$text, 'status'=>'受付', 'comment'=>'', 'created_at'=>$now, 'updated_at'=>$now]);
      reply(['ok'=>true,'token'=>$token]);
    }
    if ($action==='ticket') {
      $token=(string)($input['token']??'');
      if (!preg_match('/\A[a-f0-9]{64}\z/',$token)) err('確認用リンクが正しくありません。',404);
      $db=dbConnection($config);
      $stmt=$db->prepare('SELECT text, status, comment, created_at, updated_at FROM koemaru_feedback WHERE token = :token LIMIT 1');
      $stmt->execute(['token'=>$token]);
      $found=$stmt->fetch();
      if (!$found) err('この声は見つかりませんでした。',404);
      reply(['ok'=>true,'item'=>$found]);
    }
    if ($action==='admin_login') {
      $now=time(); $_SESSION['admin_attempts']=array_values(array_filter($_SESSION['admin_attempts'] ?? [],fn($t)=>$t>$now-600)); if(count($_SESSION['admin_attempts'])>=8) err('しばらく待ってからお試しください。',429);
      if (!hash_equals((string)$config['admin_password'],(string)($input['password']??''))) { $_SESSION['admin_attempts'][]=$now; err('管理者パスワードが違います。',403); } session_regenerate_id(true); $_SESSION['admin']=true; $_SESSION['admin_attempts']=[]; reply(['ok'=>true]);
    }
    if ($action==='admin_list') {
      if(empty($_SESSION['admin'])) err('管理者ログインが必要です。',403);
      $db=dbConnection($config);
      $items=$db->query('SELECT token, text, status, comment, created_at, updated_at FROM koemaru_feedback ORDER BY id DESC')->fetchAll();
      reply(['ok'=>true,'items'=>$items]);
    }
    if ($action==='admin_update') {
      if(empty($_SESSION['admin'])) err('管理者ログインが必要です。',403);
      $token=(string)($input['token']??'');
      $status=(string)($input['status']??'');
      $comment=trim((string)($input['comment']??''));
      if (!preg_match('/\A[a-f0-9]{64}\z/',$token) || !in_array($status,['受付','検討中','対応予定','改善済み'],true) || strlen($comment)>3000) err('入力内容を確認してください。');
      $db=dbConnection($config);
      $stmt=$db->prepare('UPDATE koemaru_feedback SET status = :status, comment = :comment, updated_at = :updated_at WHERE token = :token');
      $stmt->execute(['status'=>$status, 'comment'=>$comment, 'updated_at'=>date('c'), 'token'=>$token]);
      if ($stmt->rowCount()===0) {
        // 内容が同じ更新でも、対象が存在するなら成功として扱う。
        $check=$db->prepare('SELECT 1 FROM koemaru_feedback WHERE token = :token LIMIT 1');
        $check->execute(['token'=>$token]);
        if (!$check->fetchColumn()) err('対象が見つかりません。',404);
      }
      reply(['ok'=>true]);
    }
    err('不明な操作です。',404);
  } catch (PDOException $ex) { error_log('koemaru: database operation failed'); err('データベースの処理に失敗しました。接続設定とテーブルを確認してください。',500); } catch (RuntimeException $ex) { error_log('koemaru: '.$ex->getMessage()); err($ex->getMessage(),500); } catch (Throwable $ex) { error_log('koemaru: '.$ex->getMessage()); err('処理できませんでした。設定や保存先を確認してください。',500); }
}
$authorized=!empty($_SESSION['authorized']);
?>
<!doctype html>
<html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="<?=e($csrf)?>"><title>こえまる｜その声、きかせて。</title><link rel="stylesheet" href="style.css"><script src="app.js" defer></script></head>
<body data-authorized="<?=$authorized?'1':'0'?>" data-demo="<?=empty($config['openai_api_key'])?'1':'0'?>">
<header class="top"><a class="brand" href="./"><span class="brand-mark">◒</span><span>こえまる<small>KOEMARU</small></span></a><span class="topnote">あなたの声から、ちょっとずつ。</span><?php if($authorized): ?><button class="quiet" id="admin-open" type="button">管理者</button><?php endif; ?></header>
<?php if(!$authorized): ?>
<main class="login-wrap"><div class="login-card"><img src="assets/koemaru.png" alt="こえまる" class="login-avatar"><p class="eyebrow">HELLO, KOEMARU!</p><h1>ようこそ、<br>こえまるへ。</h1><p>お試し中のアプリです。<br>共有パスワードを入力してね。</p><form id="login-form"><label for="site-pass">共有パスワード</label><input id="site-pass" type="password" autocomplete="current-password" required><button class="button primary full" type="submit">はじめる <span>→</span></button><p class="error" id="login-error" role="alert"></p></form></div></main>
<?php else: ?>
<main class="layout"><aside class="intro"><span class="eyebrow"><span class="spark">✳</span> あなたの声から、未来をつくる</span><h1>その「こうだったら<br><em>いいな」</em>、<br>聞かせて！</h1><p class="intro-copy">まとまっていなくても大丈夫。<br>おしゃべりしながら、一緒に考えよう。</p><div class="mascot-wrap"><img src="assets/koemaru.png" alt="にっこり笑う、こえまる" class="mascot"><span class="mascot-label">はじめまして、<br><b>こえまる</b>です！</span></div><div class="steps"><div><span>01</span><b>話す</b><small>いつもの言葉で</small></div><div><span>02</span><b>届ける</b><small>確認して送信</small></div><div><span>03</span><b>つながる</b><small>その後をチェック</small></div></div></aside>
<section class="main-content"><div id="chat-view" class="panel chat-panel"><div class="panel-head"><div class="mini-avatar"><img src="assets/koemaru.png" alt=""></div><div><strong>こえまるとおしゃべり</strong><small>あなたの声、きかせてね</small></div><span class="online">● おはなし中</span></div><div class="demo-banner" id="demo-banner" hidden>画面確認モード：まだAIには接続していません</div><div class="conversation" id="conversation" aria-live="polite"><div class="message assistant"><div class="bubble">こんにちは！こえまるだよ。<br>使っていて気になったことや、<br>「こうだったらいいな」はある？</div><span>こえまる</span></div><div class="prompt-hint">まとまってなくても、ひとことで大丈夫 ☺</div></div><form id="chat-form" class="compose"><label class="sr-only" for="message">こえまるへのメッセージ</label><textarea id="message" rows="2" maxlength="1000" placeholder="たとえば、もっと簡単に使えたら…"></textarea><button class="send" aria-label="送信" type="submit">↑</button></form><div class="chat-actions"><button id="summarize" class="button secondary" type="button">話した内容をまとめる <span>↗</span></button><p>入力内容はAIサービスに送信されます。<br>個人情報や秘密の情報は入力しないでね。</p></div><p class="error" id="chat-error" role="alert"></p></div>
<div id="review-view" class="panel view" hidden><div class="view-head"><span class="eyebrow">ALMOST THERE</span><h2>こんな内容で<br>届けるよ！</h2><p>こえまるが整理したよ。違っていたら自由になおしてね。</p></div><label for="summary-text" class="field-label">あなたの声</label><textarea id="summary-text" rows="7" maxlength="1800"></textarea><p class="note">この内容のみ保存します。会話全文は保存しません。</p><div class="button-row"><button id="back-chat" class="button secondary" type="button">会話にもどる</button><button id="save" class="button primary" type="button">この声を届ける！ <span>→</span></button></div><p id="review-error" class="error" role="alert"></p></div>
<div id="thanks-view" class="panel view" hidden><span class="eyebrow">THANK YOU!</span><h2>声を届けてくれて、<br>ありがとう！</h2><p>この先の状況は、あなた専用のリンクから確認できるよ。</p><div class="secret-box"><strong>大切な確認リンク</strong><p>このリンクを知る人は内容を見られます。自分だけで保管してね。紛失すると再表示できません。</p><a id="ticket-link" href="#"></a><button id="copy-link" class="button secondary" type="button">リンクをコピー</button><p id="copy-result" role="status"></p></div><a id="check-ticket" class="button primary" href="#">声のゆくえを見る →</a><p class="note">画面確認モードでは、AIではなく固定の返答を表示しています。</p></div>
<div id="ticket-view" class="panel view" hidden><span class="eyebrow">YOUR VOICE</span><h2>あなたの声のゆくえ 🌱</h2><p>届けてくれた声と、いまの状況だよ。</p><div id="ticket-content"></div><a class="back-link" href="./">← 新しく話しかける</a></div>
<div id="admin-view" class="panel view" hidden><span class="eyebrow">FOR THE TEAM</span><h2>声の管理</h2><p>状況は実際の対応に合わせて更新してください。</p><form id="admin-login"><label for="admin-password" class="field-label">管理者パスワード</label><input id="admin-password" type="password" autocomplete="current-password" required><button type="submit" class="button primary">ログイン</button></form><p id="admin-error" class="error" role="alert"></p><div id="admin-list"></div><a class="back-link" href="./">← 会話にもどる</a></div>
<footer class="footer"><span>✳</span> ひとつの声が、明日をちょっとよくする。</footer></section></main>
<?php endif; ?></body></html>
