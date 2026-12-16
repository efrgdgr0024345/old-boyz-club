<?php
/* OBC_DOOR */
header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="en-AU">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Financial Ties</title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100svh;display:grid;place-items:center;background:#faf0e9;color:#081e2b;font-family:system-ui,sans-serif}
main{width:min(92vw,102svh,850px);text-align:center;padding:4svh 0;container-type:inline-size}
img{display:block;width:72%;margin:auto;aspect-ratio:833/535;object-fit:cover}
h1{margin:.12em 0 0;font:bold 11.9cqw/1 "Times New Roman",serif;letter-spacing:-.055em;text-transform:uppercase;white-space:nowrap}
p{margin:2.3cqw 0 0;color:#08466a;font-size:clamp(16px,4cqw,32px);font-weight:500}
a{display:inline-block;margin-top:4cqw;background:#03466c;color:white;text-decoration:none;border-radius:9.6px;padding:.7em 1.6em;font-size:clamp(13.6px,2.56cqw,20.8px);font-weight:650}
a:hover{background:#082f49}
a:focus-visible{outline:3px solid #ab421b;outline-offset:4px}
</style>
<main>
<img src="data:image/webp;base64,ARTWORK" alt="Three directors connected by their knotted ties">
<h1>Financial Ties</h1>
<p>Australian board connections</p>
<a href="<?=defined('FT_LOCAL_DOOR') ? '?overview=1' : 'loader.php'?>">Open the directory</a>
</main>
</html>
