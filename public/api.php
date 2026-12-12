<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game.php';
header('X-Content-Type-Options: nosniff');header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');
try{
 if($_SERVER['REQUEST_METHOD']==='GET'&&isset($_GET['view'])){
  if(!is_string($_GET['view']))fail('网页快照参数不正确。');$db=store();
  if(isset($_GET['resource'])){if(!is_string($_GET['resource'])||strlen($_GET['resource'])>2048)fail('资源网址不正确。');header('Access-Control-Allow-Origin: *');output_page_resource($db,$_GET['view'],$_GET['resource']);}
  output_original_page($db,$_GET['view']);
 }
 if($_SERVER['REQUEST_METHOD']==='GET'&&isset($_GET['asset'])){
  $id=$_GET['asset'];if(!is_string($id)||!preg_match('/^[a-f0-9]{64}$/D',$id))fail('图片不存在。',404);$path=data_dir().'/images/'.$id.'.jpg';if(!is_file($path))fail('图片已过期。',404);header('Content-Type: image/jpeg');header('Cache-Control: public,max-age=3600');readfile($path);exit;
 }
 header('Content-Type: application/json; charset=utf-8');if($_SERVER['REQUEST_METHOD']!=='POST')fail('仅支持 POST。',405);if(!str_starts_with(strtolower($_SERVER['CONTENT_TYPE']??''),'application/json'))fail('请使用 JSON 请求。',415);
 if(isset($_SERVER['HTTP_ORIGIN'])){$o=parse_url($_SERVER['HTTP_ORIGIN']);$actual=($o['host']??'').(isset($o['port'])?':'.$o['port']:'');if(strtolower($actual)!==strtolower($_SERVER['HTTP_HOST']??''))fail('不允许跨站请求。',403);}
 $limit=($_SERVER['HTTP_X_RAIDERS_LAYOUT']??'')==='1'?2000000:32768;if((int)($_SERVER['CONTENT_LENGTH']??0)>$limit)fail('请求过大。',413);$raw=file_get_contents('php://input',false,null,0,$limit+1);if(strlen($raw)>$limit)fail('请求过大。',413);$input=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(!is_array($input))fail('JSON 格式错误。');if(strlen($raw)>32768&&($input['action']??'')!=='layout')fail('请求过大。',413);echo json_encode(['ok'=>true]+handle_action(store(),$input),JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(GameError $e){http_response_code($e->getCode()?:400);echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);}
catch(JsonException $e){http_response_code(400);echo json_encode(['ok'=>false,'error'=>'JSON 格式错误。'],JSON_UNESCAPED_UNICODE);}
catch(Throwable $e){http_response_code(503);echo json_encode(['ok'=>false,'error'=>'服务暂不可用，请检查 PHP 扩展和数据目录权限。'],JSON_UNESCAPED_UNICODE);}
