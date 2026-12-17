<?php
require '/var/www/vendor/autoload.php';
$cfg = require '/var/www/config.php';

$wantsHtml = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html');

function respond($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function render_page($files, $message = '', $isError = false) {
    ?>
<!doctype html>
<meta charset="utf-8">
<title>Upload</title>
<style>
  body { font-family: sans-serif; max-width: 800px; margin: 2rem auto; }
  form { display: grid; gap: .75rem; max-width: 400px; margin-bottom: 2rem; }
  table { border-collapse: collapse; width: 100%; }
  th, td { border-bottom: 1px solid #ccc; padding: .5rem; text-align: left; }
  .ok { color: #176f2c; } .err { color: #b00020; }
</style>
<h1>Upload a file</h1>
<?php if ($message): ?>
  <p class="<?= $isError ? 'err' : 'ok' ?>"><?= htmlspecialchars($message) ?></p>
<?php endif; ?>
<form method="post" enctype="multipart/form-data">
  <input type="file" name="file" required>
  <input type="text" name="description" placeholder="Description">
  <button type="submit">Upload</button>
</form>
<h2>Stored files</h2>
<?php if (!$files): ?>
  <p>No files yet.</p>
<?php else: ?>
  <table>
    <tr><th>Filename</th><th>Description</th><th>Uploaded (UTC)</th></tr>
    <?php foreach ($files as $f): ?>
      <tr>
        <td><?= htmlspecialchars($f['filename']) ?></td>
        <td><?= htmlspecialchars($f['description']) ?></td>
        <td><?= htmlspecialchars($f['uploaded_at']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
<?php endif;
    exit;
}

function list_files($db) {
    return $db->query("SELECT filename, description, uploaded_at FROM files ORDER BY uploaded_at DESC")
              ->fetchAll(PDO::FETCH_ASSOC);
}

$db = null;
try {
    $s3 = new Aws\S3\S3Client(['version' => 'latest', 'region' => $cfg['region']]);
    $db = new PDO(
        "mysql:host={$cfg['db_host']};dbname=filesdb;charset=utf8mb4",
        'admin',
        $cfg['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $db->exec("CREATE TABLE IF NOT EXISTS files (
        filename VARCHAR(255) PRIMARY KEY,
        description TEXT,
        uploaded_at DATETIME
    )");

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            $msg = "form field 'file' is required (max 50 MB)";
            if ($wantsHtml) { http_response_code(400); render_page(list_files($db), $msg, true); }
            respond(['error' => $msg], 400);
        }

        $filename    = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($_FILES['file']['name']));
        $description = $_POST['description'] ?? '';

        $s3->putObject([
            'Bucket'     => $cfg['bucket'],
            'Key'        => $filename,
            'SourceFile' => $_FILES['file']['tmp_name'],
        ]);

        $db->prepare(
            "INSERT INTO files (filename, description, uploaded_at)
             VALUES (?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE description = VALUES(description), uploaded_at = VALUES(uploaded_at)"
        )->execute([$filename, $description]);

        if ($wantsHtml) {
            header('Location: /?ok=' . urlencode($filename));
            exit;
        }
        respond(['filename' => $filename, 'description' => $description], 201);
    }

    $files = list_files($db);
    if ($wantsHtml) {
        $msg = isset($_GET['ok']) ? 'Uploaded: ' . $_GET['ok'] : '';
        render_page($files, $msg);
    }
    respond($files);
} catch (Throwable $e) {
    if ($wantsHtml) {
        http_response_code(500);
        render_page([], 'Error: ' . $e->getMessage(), true);
    }
    respond(['error' => $e->getMessage()], 500);
}