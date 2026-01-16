<?php
session_start();
require_once '../includes/db.php';
require_once '../includes/config.php';
require_once '../includes/simple_html_dom.php';

function fetch_html($url) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36');
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
    $html = curl_exec($ch);
    curl_close($ch);
    return $html ? str_get_html($html) : false;
}

function slugify($text) {
    $text = preg_replace('~[^\pL\d]+~u', '-', $text);
    $text = iconv('utf-8', 'us-ascii//TRANSLIT', $text);
    $text = preg_replace('~[^-\w]+~', '', $text);
    $text = trim($text, '-');
    $text = preg_replace('~-+~', '-', $text);
    return strtolower($text);
}

function extract_chapter_number($url, $title = '') {
    $patterns = [
        '/chapter[\s\-_]*(\d+\.\d+)/i',
        '/chapter[\s\-_]*(\d+\-\d+)/i',
        '/chapter[\s\-_]*(\d+)/i',
        '/ch\.?[\s\-_]*(\d+\.\d+)/i',
        '/ch\.?[\s\-_]*(\d+\-\d+)/i',
        '/ch\.?[\s\-_]*(\d+)/i',
        '/\b(\d+\.\d+)\b/',
        '/\b(\d+\-\d+)\b/',
        '/\bchapter\s*(\d+)\b/i',
        '/\bch\.?\s*(\d+)\b/i'
    ];

    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $title, $match)) {
            return str_replace('-', '.', $match[1]);
        }
    }
    
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $url, $match)) {
            return str_replace('-', '.', $match[1]);
        }
    }
    
    return 'Unknown';
}

function scrape_comic($pdo, $comic_url) {
    ob_start();
    try {
        $start_time = microtime(true);
        echo "Memulai scraping: " . date('Y-m-d H:i:s') . "<br>";
        
        $html = fetch_html($comic_url);
        if (!$html) {
            echo "Gagal mengakses $comic_url<br>";
            return false;
        }

        $comic_title = $html->find('h1.entry-title', 0)->plaintext ?? 'Unknown';
        $parts = preg_split('/Komik\s+/i', $comic_title, 2);
        $comic_title = count($parts) > 1 ? trim($parts[1]) : trim($comic_title);
        $comic_slug = slugify($comic_title);

        $stmt = $pdo->prepare("INSERT INTO comics (title, slug, external_url, created_at) 
                              VALUES (?, ?, ?, NOW()) 
                              ON DUPLICATE KEY UPDATE title = ?, slug = ?, external_url = ?");
        $stmt->execute([$comic_title, $comic_slug, $comic_url, $comic_title, $comic_slug, $comic_url]);

        $stmt = $pdo->prepare("SELECT id FROM comics WHERE external_url = ?");
        $stmt->execute([$comic_url]);
        $comic_id = $stmt->fetchColumn();

        if (!$comic_id) {
            echo "Gagal mendapatkan comic_id untuk $comic_url<br>";
            return false;
        }

        $stmt = $pdo->prepare("SELECT MAX(CAST(chapter_number AS DECIMAL(10,2))) as max_chapter 
                               FROM chapters 
                               WHERE comic_id = ?");
        $stmt->execute([$comic_id]);
        $max_chapter = $stmt->fetchColumn() ?: 0;

        $chapter_list = $html->find('div#chapter_list ul li a');
        if (!$chapter_list) {
            echo "Tidak menemukan daftar chapter.<br>";
            return false;
        }

        $new_chapters_found = false;
        $total_new = 0;
        $processed_chapters = 0;
        $processed_chapter_numbers = []; 

        foreach ($chapter_list as $chapter) {
            $chapter_url = $chapter->href;
            $chapter_title = $chapter->find('span.lchx', 0)->plaintext ?? "Chapter " . extract_chapter_number($chapter_url);
            $chapter_title = trim($chapter_title);
            $chapter_number = extract_chapter_number($chapter_url, $chapter_title);

            $stmt = $pdo->prepare("SELECT id FROM chapters 
                                  WHERE comic_id = ? 
                                  AND external_url = ?");
            $stmt->execute([$comic_id, $chapter_url]);
            if ($stmt->fetch()) {
                echo "Chapter already exists, skipping<br>";
                continue;
            }

            $chapter_number_float = floatval(str_replace(',', '.', $chapter_number));
            
            if ($chapter_number_float <= $max_chapter) {
                echo "Skipping chapter $chapter_number (<= max_chapter $max_chapter)<br>";
                continue;
            }

            $slug_chapter_number = str_replace('.', '-', $chapter_number);
            $chapter_slug = $comic_slug . '-chapter-' . $slug_chapter_number;
            
            $stmt = $pdo->prepare("INSERT INTO chapters (comic_id, chapter_number, title, slug, external_url, created_at) 
                                   VALUES (?, ?, ?, ?, ?, NOW())");
            $stmt->execute([$comic_id, $chapter_number, $chapter_title, $chapter_slug, $chapter_url]);
            $chapter_id = $pdo->lastInsertId();
            
            $chapter_html = fetch_html($chapter_url);
            if (!$chapter_html) {
                echo "Gagal mengakses chapter: $chapter_url<br>";
                continue;
            }

            $images = $chapter_html->find('div#chimg-auh img');
            if (!$images) {
                echo "Tidak ada gambar di chapter: $chapter_title<br>";
                continue;
            }

            $image_data = [];
            foreach ($images as $index => $img) {
                
                $img_url = str_replace(' ', '%20', $img->src);
                $image_data[] = [
                    'chapter_id' => $chapter_id,
                    'page_number' => $index + 1,
                    'image' => $img_url
                ];
            }

            $placeholders = [];
            $values = [];
            foreach ($image_data as $row) {
                $placeholders[] = '(?, ?, ?)';
                $values[] = $row['chapter_id'];
                $values[] = $row['page_number'];
                $values[] = $row['image'];
            }
            
            $sql = "INSERT INTO pages (chapter_id, page_number, image) VALUES " . implode(',', $placeholders);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($values);

            $total_new++;
            $processed_chapters++;
            echo "✅ Berhasil memproses Chapter $chapter_number (".count($images)." gambar)<br>";
            ob_flush();
            flush();
        }

        $execution_time = round(microtime(true) - $start_time, 2);
        echo "<br>📊 Ringkasan:<br>";
        echo "- Komik: $comic_title<br>";
        echo "- Chapter baru diproses: $processed_chapters<br>";
        echo "- Waktu eksekusi: {$execution_time} detik<br>";
        
        return true;
    } catch (Exception $e) {
        echo "❌ Error: " . $e->getMessage() . "<br>";
        return false;
    } finally {
        ob_end_flush();
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scrape Comic</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            background-color: #f4f4f4;
            color: #333;
            padding: 20px;
            max-width: 800px;
            margin: 0 auto;
        }
        .container {
            background: white;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 0 10px rgba(0,0,0,0.1);
        }
        h1 {
            font-size: 24px;
            margin-bottom: 20px;
        }
        button {
            background: #4CAF50;
            color: white;
            padding: 10px 20px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 16px;
        }
        button:hover {
            background: #45a049;
        }
        pre {
            background: #f8f8f8;
            padding: 10px;
            border-radius: 4px;
            overflow-x: auto;
            max-height: 500px;
            overflow-y: auto;
        }
        .status {
            color: #2c3e50;
            padding: 10px;
            margin: 10px 0;
            border-left: 4px solid #3498db;
            background: #ecf0f1;
        }
        .success { color: #2ecc71; }
        .warning { color: #f39c12; }
        .error { color: #e74c3c; }
    </style>
</head>
<body>
    <div class="container">
        <h1>Scrape Comic</h1>
        <?php
        if (isset($_GET['scrape'])) {
            echo "<pre>";
            $comic_url = 'https://komikindo.rip/komik/god-of-martial-arts/';
            scrape_comic($pdo, $comic_url);
            echo "</pre>";
        } else {
            echo '<p>Klik tombol di bawah untuk memulai scraping:</p>';
            echo '<button onclick="window.location.href=\'?scrape=1\'">Jalankan Scraping</button>';
        }
        ?>
    </div>
</body>
</html>