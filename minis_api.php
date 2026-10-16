<?php
// Miniatures Projects API

// Secrets live in config.php, which is NOT in git. See config.example.php.
$configFile = __DIR__ . '/config.php';
if (!file_exists($configFile)) {
    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(['error' => 'config.php is missing on the server']);
    exit;
}
$config = require $configFile;
$edit_password = $config['edit_password'];
$db_host = $config['db_host'];
$db_name = $config['db_name'];
$db_user = $config['db_user'];
$db_pass = $config['db_pass'];

// Upload directory for images
$upload_dir = 'uploads/minis/';

// Enable CORS
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// Connect to database
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed']);
    exit;
}

// Initialize table if it doesn't exist
function initTable($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS minis (
        id INT AUTO_INCREMENT PRIMARY KEY,
        gang VARCHAR(50) NOT NULL,
        num VARCHAR(20) NOT NULL,
        name VARCHAR(255),
        type VARCHAR(255),
        weapons TEXT,
        paint TEXT,
        status VARCHAR(50) DEFAULT 'unpainted',
        image_url VARCHAR(500),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

initTable($pdo);

// Ensure upload directory exists
if (!file_exists($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

// Get action from request
$action = $_GET['action'] ?? $_POST['action'] ?? '';

// Password check for write operations
function checkPassword($required_password) {
    $provided = (string)($_POST['password'] ?? $_GET['password'] ?? '');
    if ($required_password === '' || !hash_equals($required_password, $provided)) {
        sleep(1); // slows down password guessing
        http_response_code(401);
        echo json_encode(['error' => 'Invalid password']);
        exit;
    }
}

switch ($action) {
    case 'load':
        // Load all minis
        $minis = $pdo->query("SELECT * FROM minis ORDER BY created_at ASC")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['minis' => $minis]);
        break;

    case 'save':
        checkPassword($edit_password);

        $id = $_POST['id'] ?? null;
        $gang = $_POST['gang'] ?? '';
        $num = $_POST['num'] ?? '';
        $name = $_POST['name'] ?? '';
        $type = $_POST['type'] ?? '';
        $weapons = $_POST['weapons'] ?? '';
        $paint = $_POST['paint'] ?? '';
        $status = $_POST['status'] ?? 'unpainted';

        $image_url = null;

        // Handle image upload
        if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $tmp_name = $_FILES['image']['tmp_name'];
            $extension = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));

            // Validate extension
            if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid image format']);
                exit;
            }

            // Generate unique filename
            $filename = $gang . '_' . $num . '_' . time() . '.' . $extension;
            $filepath = $upload_dir . $filename;

            // Resize image if needed
            $img_info = getimagesize($tmp_name);
            $width = $img_info[0];
            $height = $img_info[1];
            $max_size = 800;

            if ($width > $max_size || $height > $max_size) {
                // Resize
                if ($width > $height) {
                    $new_width = $max_size;
                    $new_height = intval($height * $max_size / $width);
                } else {
                    $new_height = $max_size;
                    $new_width = intval($width * $max_size / $height);
                }

                $src = imagecreatefromstring(file_get_contents($tmp_name));
                $dst = imagecreatetruecolor($new_width, $new_height);
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $new_width, $new_height, $width, $height);
                imagejpeg($dst, $filepath, 90);
                imagedestroy($src);
                imagedestroy($dst);
            } else {
                move_uploaded_file($tmp_name, $filepath);
            }

            $image_url = $filepath;

            // Delete old image if updating
            if ($id) {
                $stmt = $pdo->prepare("SELECT image_url FROM minis WHERE id = ?");
                $stmt->execute([$id]);
                $old = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($old && $old['image_url'] && file_exists($old['image_url'])) {
                    unlink($old['image_url']);
                }
            }
        } elseif ($id) {
            // Keep existing image if not uploading new one
            $stmt = $pdo->prepare("SELECT image_url FROM minis WHERE id = ?");
            $stmt->execute([$id]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $image_url = $existing['image_url'];
            }
        }

        if ($id) {
            // Update existing
            $stmt = $pdo->prepare("UPDATE minis SET gang=?, num=?, name=?, type=?, weapons=?, paint=?, status=?, image_url=? WHERE id=?");
            $stmt->execute([$gang, $num, $name, $type, $weapons, $paint, $status, $image_url, $id]);
            echo json_encode(['success' => true, 'id' => $id, 'image_url' => $image_url]);
        } else {
            // Insert new
            $stmt = $pdo->prepare("INSERT INTO minis (gang, num, name, type, weapons, paint, status, image_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$gang, $num, $name, $type, $weapons, $paint, $status, $image_url]);
            echo json_encode(['success' => true, 'id' => $pdo->lastInsertId(), 'image_url' => $image_url]);
        }
        break;

    case 'delete':
        checkPassword($edit_password);

        $id = $_POST['id'] ?? $_GET['id'] ?? null;
        if (!$id) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing id']);
            exit;
        }

        // Delete image file
        $stmt = $pdo->prepare("SELECT image_url FROM minis WHERE id = ?");
        $stmt->execute([$id]);
        $mini = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($mini && $mini['image_url'] && file_exists($mini['image_url'])) {
            unlink($mini['image_url']);
        }

        // Delete record
        $stmt = $pdo->prepare("DELETE FROM minis WHERE id = ?");
        $stmt->execute([$id]);
        echo json_encode(['success' => true]);
        break;

    case 'import':
        checkPassword($edit_password);

        $json = file_get_contents('php://input');
        $data = json_decode($json, true);

        if (!$data || !isset($data['minis'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid data format']);
            exit;
        }

        // Ensure upload directory exists
        if (!file_exists($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        $stmt = $pdo->prepare("INSERT INTO minis (gang, num, name, type, weapons, paint, status, image_url, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $imported = 0;
        $images_downloaded = 0;

        foreach ($data['minis'] as $mini) {
            $local_image_url = null;

            // Download image from Supabase if exists
            if (!empty($mini['image_url'])) {
                $img_data = @file_get_contents($mini['image_url']);
                if ($img_data) {
                    $filename = $mini['gang'] . '_' . $mini['num'] . '_' . time() . '_' . $imported . '.jpg';
                    $filepath = $upload_dir . $filename;
                    if (file_put_contents($filepath, $img_data)) {
                        $local_image_url = $filepath;
                        $images_downloaded++;
                    }
                }
            }

            $stmt->execute([
                $mini['gang'] ?? '',
                $mini['num'] ?? '',
                $mini['name'] ?? '',
                $mini['type'] ?? '',
                $mini['weapons'] ?? '',
                $mini['paint'] ?? '',
                $mini['status'] ?? 'unpainted',
                $local_image_url,
                $mini['created_at'] ?? date('Y-m-d H:i:s')
            ]);
            $imported++;
        }

        echo json_encode(['success' => true, 'imported' => $imported, 'images_downloaded' => $images_downloaded]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action']);
}
?>
