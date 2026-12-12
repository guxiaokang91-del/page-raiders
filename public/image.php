<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game.php';
require dirname(__DIR__).'/src/image-room.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cross-Origin-Resource-Policy: same-origin');
header('Cache-Control: no-store');

try {
 $method=$_SERVER['REQUEST_METHOD']??'';
 if ($method==='GET') {
  if (!is_string($_GET['asset']??null)) fail('图片不存在。',404);
  $db=store();
  image_room_store($db);
  $webp=read_uploaded_image($db,$_GET['asset']);
  header('Content-Type: image/webp');
  header('Content-Length: '.strlen($webp));
  echo $webp;
  exit;
 }
 if ($method!=='POST') {header('Allow: GET, POST');fail('方法不支持。',405);}
 $origin=$_SERVER['HTTP_ORIGIN']??'';
 if ($origin!=='') {
  $address=parse_url($origin);
  $host=($address['host']??'').(isset($address['port'])?':'.$address['port']:'');
  if (strtolower($host)!==strtolower($_SERVER['HTTP_HOST']??'')) fail('不允许跨站上传。',403);
 }
 if ((int)($_SERVER['CONTENT_LENGTH']??0)>MAX_WEBP_UPLOAD+16384) fail('上传请求过大。',413);
 if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE']??''),'multipart/form-data;')) fail('请使用图片上传表单。',415);
 $file=$_FILES['image']??null;
 $name=$_POST['name']??'';
 $mobile=$_POST['mobile']??'0';
 if (!is_array($file) || !is_string($name) || strlen($name)>256 || !in_array($mobile,['0','1'],true)) fail('上传参数不正确。');
 $db=store();
 rate($db,'create',6,[]);
 $webp=validate_webp_upload($file);
 image_room_store($db);
 $created=create_uploaded_room($db,$webp,$name,$mobile==='1');
 header('Content-Type: application/json; charset=utf-8');
 echo json_encode(['ok'=>true]+$created,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
 $status=$error instanceof GameError?$error->getCode():503;
 http_response_code($status);
 header('Content-Type: application/json; charset=utf-8');
 echo json_encode(['ok'=>false,'error'=>$error instanceof GameError?$error->getMessage():'图片房间暂不可用，请稍后重试。'],JSON_UNESCAPED_UNICODE);
}
