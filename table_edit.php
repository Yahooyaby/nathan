<?php

$file = $_GET['filename'] ?? '';
$file = urldecode($file);
$file = basename($file);

// проверка имени (кириллица разрешена)
if (!$file || !preg_match('/^[\p{L}\p{N}._ -]+$/u', $file)) {
    http_response_code(400);
    exit('Invalid filename');
}

$filePath = __DIR__ . "/xlsx/" . $file;

if (!file_exists($filePath)) {
    http_response_code(404);
    exit('File not found');
}

// файл должен быть доступен контейнеру
$fileMtime = filemtime($filePath);
$fileUrl = "http://103.88.243.73:8228/xlsx/" . rawurlencode($file) . '?v=' . $fileMtime;

// ключ (обязательно уникальный)
$key = md5($file . $fileMtime . filesize($filePath));

// callback
$callbackUrl = "http://103.88.243.73:8228/callback.php?filename=" . rawurlencode($file) . "&base_mtime=" . $fileMtime;

?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Table Editor</title>
</head>
<body style="margin:0;">

<div id="editor" style="width:100%;height:100vh;"></div>

<script src="http://103.88.243.73:8228/web-apps/apps/api/documents/api.js"></script>

<script>
var docEditor = new DocsAPI.DocEditor("editor", {
    document: {
        fileType: "xlsx",
        key: "<?= $key ?>",
        title: "<?= htmlspecialchars($file, ENT_QUOTES) ?>",
        url: "<?= $fileUrl ?>"
    },
    documentType: "cell",
    editorConfig: {
        mode: "edit",
        callbackUrl: "<?= $callbackUrl ?>",
        customization: {
            forcesave: true
        }
    }
});
</script>

<style>
body {
    height: 100vh;
}
</style>

</body>
</html>
