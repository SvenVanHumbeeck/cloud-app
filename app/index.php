<?php
require '/var/www/vendor/autoload.php';
$cfg = require '/var/www/config.php';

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

$s3 = new Aws\S3\S3Client(['version' => 'latest', 'region' => $cfg['region']]);

if (isset($_GET['download'])) {
    $stmt = $db->prepare("SELECT filename FROM files WHERE filename = ?");
    $stmt->execute([$_GET['download']]);
    $name = $stmt->fetchColumn();
    if (!$name) {
        http_response_code(404);
        exit('File not found');
    }
    $cmd = $s3->getCommand('GetObject', [
        'Bucket'                     => $cfg['bucket'],
        'Key'                        => $name,
        'ResponseContentDisposition' => 'attachment; filename="' . $name . '"',
    ]);
    header('Location: ' . $s3->createPresignedRequest($cmd, '+5 minutes')->getUri());
    exit;
}

$files = $db->query("SELECT filename, description, uploaded_at FROM files ORDER BY uploaded_at DESC")
            ->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<meta charset="utf-8">
<title>Files</title>
<style>
  body { font-family: sans-serif; max-width: 800px; margin: 2rem auto; }
  table { border-collapse: collapse; width: 100%; }
  th, td { border-bottom: 1px solid #ccc; padding: .5rem; text-align: left; }
</style>
<h1>Uploaded files</h1>
<?php if (!$files): ?>
  <p>No files yet.</p>
<?php else: ?>
  <table>
    <tr><th>Filename</th><th>Description</th><th>Uploaded (UTC)</th><th></th></tr>
    <?php foreach ($files as $f): ?>
      <tr>
        <td><?= htmlspecialchars($f['filename']) ?></td>
        <td><?= htmlspecialchars($f['description']) ?></td>
        <td><?= htmlspecialchars($f['uploaded_at']) ?></td>
        <td><a href="?download=<?= urlencode($f['filename']) ?>">Download</a></td>
      </tr>
    <?php endforeach; ?>
  </table>
<?php endif; ?>