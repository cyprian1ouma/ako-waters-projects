<?php
/**
 * Utility script to import projects from existing images in img/projects.
 *
 * Usage:
 * 1. Log into the admin dashboard.
 * 2. Visit: /admin/import_projects_from_images.php in your browser.
 * 3. The script will:
 *    - Create one project per subfolder in img/projects (if it doesn't already exist).
 *    - Use the first image in the folder as the featured project image.
 *    - Attach the remaining images as additional project_images entries.
 *
 * It is safe to run multiple times; it will skip projects that already exist (by slug).
 */

session_start();

// Only allow logged-in admins
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/database.php';

/**
 * Generate a slug from a title.
 */
function ipi_generate_slug($title)
{
    $slug = strtolower($title);
    $slug = preg_replace('/[^a-z0-9-]/', '-', $slug);
    $slug = preg_replace('/-+/', '-', $slug);
    $slug = trim($slug, '-');
    return $slug;
}

/**
 * Copy an image from img/projects to admin/uploads and return the stored filename.
 */
function ipi_copy_image_to_uploads($sourcePath)
{
    $uploadsDir = __DIR__ . '/uploads/';

    if (!file_exists($uploadsDir)) {
        mkdir($uploadsDir, 0777, true);
    }

    if (!is_writable($uploadsDir)) {
        chmod($uploadsDir, 0777);
    }

    $extension = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION));
    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
        return null;
    }

    $filename = uniqid('proj_', true) . '.' . $extension;
    $destination = $uploadsDir . $filename;

    if (!copy($sourcePath, $destination)) {
        return null;
    }

    return $filename;
}

/**
 * Build a default description based on the folder name.
 */
function ipi_build_description($folderName)
{
    $nameLower = strtolower($folderName);

    if (strpos($nameLower, 'test') !== false) {
        return "Comprehensive test pumping and performance assessment to determine sustainable yield and optimal pump sizing for the borehole system.";
    }

    if (strpos($nameLower, 'survey') !== false) {
        return "Hydrogeological survey and groundwater assessment to identify viable drilling locations and ensure long‑term water security.";
    }

    if (strpos($nameLower, 'solar') !== false) {
        return "Solar‑powered water pumping installation designed to reduce energy costs and provide clean, reliable power for continuous water supply.";
    }

    if (strpos($nameLower, 'drilling') !== false || strpos($nameLower, 'bdrilling') !== false) {
        return "Professional borehole drilling, casing and development supervised by qualified hydrogeologists and drilling engineers.";
    }

    if (strpos($nameLower, 'install') !== false) {
        return "Complete water system installation including pumps, piping, storage and control systems tailored to the client's demand profile.";
    }

    // Fallback generic description
    return "A professionally delivered water and energy project by Ako Water & Energy Solutions, combining engineering expertise with sustainable design.";
}

/**
 * Nicely format folder name into a project title.
 */
function ipi_build_title($folderName)
{
    $name = trim($folderName);
    $name = str_replace(['_', '-'], ' ', $name);
    $name = ucwords(strtolower($name));
    return $name . ' Project';
}

$baseDir     = realpath(__DIR__ . '/../img/projects');
$results     = [
    'created' => [],
    'skipped' => [],
    'errors'  => []
];

if ($baseDir === false || !is_dir($baseDir)) {
    $results['errors'][] = "Base directory img/projects could not be found.";
} else {
    // Scan immediate subfolders in img/projects
    $dirItems = scandir($baseDir);

    foreach ($dirItems as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $fullPath = $baseDir . DIRECTORY_SEPARATOR . $item;
        if (!is_dir($fullPath)) {
            // Skip loose images in the root for now
            continue;
        }

        $folderName = $item;
        $title      = ipi_build_title($folderName);
        $slug       = ipi_generate_slug($title);

        // Check if project already exists
        try {
            $stmt = $pdo->prepare("SELECT id FROM projects WHERE slug = ?");
            $stmt->execute([$slug]);
            $existing = $stmt->fetch();

            if ($existing) {
                $results['skipped'][] = "Skipped '{$title}' (already exists).";
                continue;
            }
        } catch (PDOException $e) {
            $results['errors'][] = "DB error while checking '{$title}': " . $e->getMessage();
            continue;
        }

        // Collect images inside this folder
        $images = [];
        $folderItems = scandir($fullPath);
        foreach ($folderItems as $fi) {
            if ($fi === '.' || $fi === '..') {
                continue;
            }
            $imgPath = $fullPath . DIRECTORY_SEPARATOR . $fi;
            if (!is_file($imgPath)) {
                continue;
            }

            $ext = strtolower(pathinfo($imgPath, PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
                continue;
            }

            $images[] = $imgPath;
        }

        if (empty($images)) {
            $results['skipped'][] = "No images found in folder '{$folderName}', skipped.";
            continue;
        }

        // Copy first image as featured
        $featuredSource = $images[0];
        $featuredStored = ipi_copy_image_to_uploads($featuredSource);

        if ($featuredStored === null) {
            $results['errors'][] = "Failed to copy featured image for '{$title}'.";
            continue;
        }

        $description = ipi_build_description($folderName);
        $status      = 'published';
        $url         = null;

        try {
            // Insert project
            $stmt = $pdo->prepare(
                "INSERT INTO projects (title, slug, description, image, url, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, NOW())"
            );
            $stmt->execute([$title, $slug, $description, $featuredStored, $url, $status]);

            $projectId = $pdo->lastInsertId();

            // Insert remaining images as project_images
            if (count($images) > 1) {
                $order = 0;
                $stmtImg = $pdo->prepare(
                    "INSERT INTO project_images (project_id, image, caption, sort_order, created_at)
                     VALUES (?, ?, ?, ?, NOW())"
                );

                // Skip index 0 (already used as featured)
                for ($i = 1; $i < count($images); $i++) {
                    $src = $images[$i];
                    $stored = ipi_copy_image_to_uploads($src);
                    if ($stored === null) {
                        continue;
                    }

                    $caption = $title . ' - Site Photo ' . ($i + 1);
                    $stmtImg->execute([$projectId, $stored, $caption, $order]);
                    $order++;
                }
            }

            $results['created'][] = "Created project '{$title}' from folder '{$folderName}' (" . count($images) . " image(s)).";
        } catch (PDOException $e) {
            $results['errors'][] = "DB error while creating '{$title}': " . $e->getMessage();
            continue;
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Import Projects From Images | Admin</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-50">
<?php include __DIR__ . '/includes/header.php'; ?>

<div class="max-w-5xl mx-auto px-4 py-10">
    <div class="bg-white shadow-sm rounded-xl p-6 mb-6">
        <h1 class="text-2xl font-bold text-gray-800 mb-2">Import Projects From Images</h1>
        <p class="text-gray-600 mb-4">
            Source: <code class="bg-gray-100 px-2 py-1 rounded text-sm">img/projects</code><br>
            Each subfolder becomes a single project, using all images inside it.
        </p>
        <a href="projects.php" class="inline-flex items-center px-4 py-2 bg-gray-700 text-white rounded-lg hover:bg-gray-800 text-sm">
            ← Back to Projects
        </a>
    </div>

    <div class="bg-white shadow-sm rounded-xl p-6 space-y-6">
        <?php if (!empty($results['created'])): ?>
            <div>
                <h2 class="font-semibold text-green-700 mb-2">Projects created</h2>
                <ul class="list-disc list-inside text-sm text-gray-800 space-y-1">
                    <?php foreach ($results['created'] as $msg): ?>
                        <li><?php echo htmlspecialchars($msg); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!empty($results['skipped'])): ?>
            <div>
                <h2 class="font-semibold text-yellow-700 mb-2">Skipped</h2>
                <ul class="list-disc list-inside text-sm text-gray-800 space-y-1">
                    <?php foreach ($results['skipped'] as $msg): ?>
                        <li><?php echo htmlspecialchars($msg); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!empty($results['errors'])): ?>
            <div>
                <h2 class="font-semibold text-red-700 mb-2">Errors</h2>
                <ul class="list-disc list-inside text-sm text-red-700 space-y-1">
                    <?php foreach ($results['errors'] as $msg): ?>
                        <li><?php echo htmlspecialchars($msg); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (empty($results['created']) && empty($results['skipped']) && empty($results['errors'])): ?>
            <p class="text-sm text-gray-600">
                No subfolders were found in <code class="bg-gray-100 px-2 py-1 rounded">img/projects</code>.
                Please create folders like <code class="bg-gray-100 px-2 py-1 rounded">img/projects/solar</code>, place images inside,
                then reload this page.
            </p>
        <?php endif; ?>

        <div class="pt-4 border-t border-gray-200">
            <p class="text-xs text-gray-500">
                Note: This tool is intended as a one-time helper to import existing images into the <code>projects</code> and
                <code>project_images</code> tables. Future projects can be added normally via
                the “Create Project” form.
            </p>
        </div>
    </div>
</div>

</body>
</html>

