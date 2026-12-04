<?php
// Serves uploaded expense documents to signed-in users only (files live outside the web root).
require_perm('view');
$e = row('SELECT document_path FROM expenses WHERE id = ?', [get('id')]);
if (!$e || !$e['document_path'] || !preg_match('/^[a-f0-9]{32}\.(pdf|jpg|png)$/', $e['document_path'])) { http_response_code(404); exit('Not found'); }
$path = APP_ROOT . '/storage/uploads/' . $e['document_path'];
if (!is_file($path)) { http_response_code(404); exit('File missing'); }
$types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'];
header('Content-Type: ' . $types[pathinfo($path, PATHINFO_EXTENSION)]);
header('Content-Disposition: inline; filename="' . $e['document_path'] . '"');
header('Content-Length: ' . filesize($path));
readfile($path);
exit;
