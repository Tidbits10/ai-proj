<?php
/**
 * AI Study Guide & Quiz Generator
 * A single-file PHP prototype using OpenAI API (or Google Gemini)
 *
 * Setup:
 * 1. Replace 'YOUR_API_KEY' below with your actual OpenAI API key
 * 2. Run: php -S localhost:8000
 * 3. Open: http://localhost:8000
 */

// ============================================================================
// CONFIGURATION
// ============================================================================
// NO EXTERNAL API KEYS NEEDED - ALL LOCAL PROCESSING!
// Using JSON file storage for history (no database driver needed!)
define('HISTORY_FILE', __DIR__ . '/study_history.json');

// ============================================================================
// HISTORY FUNCTIONS (JSON-BASED)
// ============================================================================
function load_history() {
    if (file_exists(HISTORY_FILE)) {
        $data = file_get_contents(HISTORY_FILE);
        return json_decode($data, true) ?: [];
    }
    return [];
}

function save_history($history) {
    file_put_contents(HISTORY_FILE, json_encode($history, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function save_to_history($lecture_notes, $output_type, $generated_content) {
    $history = load_history();
    $entry = [
        'id' => uniqid(),
        'timestamp' => date('Y-m-d H:i:s'),
        'type' => $output_type,
        'notes_preview' => substr($lecture_notes, 0, 100) . (strlen($lecture_notes) > 100 ? '...' : ''),
        'content_preview' => substr($generated_content, 0, 150) . (strlen($generated_content) > 150 ? '...' : '')
    ];
    array_unshift($history, $entry);
    // Keep only last 50 entries
    $history = array_slice($history, 0, 50);
    save_history($history);
}

function get_history($limit = 10) {
    $history = load_history();
    return array_slice($history, 0, $limit);
}

function get_history_count() {
    $history = load_history();
    return count($history);
}

// ============================================================================
// PROCESS FORM SUBMISSION
// ============================================================================
$output = '';
$error_message = '';
$success_message = '';
$history = load_history();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Retrieve and sanitize input
    $lecture_notes = isset($_POST['lecture_notes']) ? trim($_POST['lecture_notes']) : '';
    $output_type = isset($_POST['output_type']) ? trim($_POST['output_type']) : 'study_guide';
    
    // Handle file upload if provided
    if (!empty($_FILES['lecture_file']['name'])) {
        $upload_result = handle_file_upload($_FILES['lecture_file']);
        if (isset($upload_result['error'])) {
            $error_message = '❌ File Error: ' . $upload_result['error'];
        } else {
            $lecture_notes = $upload_result['content'];
        }
    }

    // Validate input
    if (empty($lecture_notes)) {
        $error_message = '❌ Error: Please paste your lecture notes.';
    } elseif (strlen($lecture_notes) < 100) {
        $error_message = '❌ Error: Lecture notes must be at least 100 characters long.';
    } else {
        // Build the prompt based on selected output type
        $output_type_text = match($output_type) {
            'quiz' => 'create a 5-question multiple-choice quiz',
            'terms' => 'summarize the key terms and concepts',
            default => 'create a comprehensive study guide'
        };

        $system_prompt = 'You are an experienced professor and educational expert. Your task is to help students learn effectively by providing clear, well-structured educational content.';

        $user_prompt = "Act as a professor. Take the following lecture notes and {$output_type_text}:\n\n" .
                       "LECTURE NOTES:\n{$lecture_notes}\n\n" .
                       "Please provide a clear, well-formatted response that helps students understand and learn the material.";

        // Make local processing call (no external APIs needed!)
        $api_response = process_locally($lecture_notes, $output_type);

        if (is_array($api_response) && isset($api_response['error'])) {
            $error_message = '❌ API Error: ' . htmlspecialchars($api_response['error']);
        } elseif (empty($api_response)) {
            $error_message = '❌ Error: Received empty response from API. Please check your API key and try again.';
        } else {
            $output = $api_response;
            $success_message = '✅ Content generated successfully & saved to history!';
            // Save to history
            save_to_history($lecture_notes, $output_type, $output);
            $history = load_history();
        }
    }
}

// ============================================================================
// FILE UPLOAD HANDLER
// ============================================================================
function handle_file_upload($file) {
    // Validate file was uploaded
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['error' => 'File upload failed. Please try again.'];
    }

    // Check file size (max 5MB)
    $max_size = 5 * 1024 * 1024; // 5MB
    if ($file['size'] > $max_size) {
        return ['error' => 'File is too large. Maximum size is 5MB.'];
    }

    // Get file extension
    $filename = $file['name'];
    $file_ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

    // Allowed extensions
    $allowed_ext = ['txt', 'pdf', 'docx', 'doc'];
    if (!in_array($file_ext, $allowed_ext)) {
        return ['error' => 'Only .txt, .pdf, .doc, and .docx files are allowed.'];
    }

    // Read file content
    $file_path = $file['tmp_name'];

    if ($file_ext === 'txt') {
        // Simple text file
        $content = file_get_contents($file_path);
    } elseif ($file_ext === 'pdf') {
        // PDF parsing (basic - extract text)
        $content = extract_text_from_pdf($file_path);
        if ($content === false) {
            return ['error' => 'Could not read PDF file. Please use a .txt file instead.'];
        }
    } elseif (in_array($file_ext, ['docx', 'doc'])) {
        // DOCX/DOC parsing
        $content = extract_text_from_docx($file_path);
        if ($content === false) {
            return ['error' => 'Could not read Word document. Please use a .txt file instead.'];
        }
    }

    // Sanitize content
    $content = trim($content);

    if (empty($content)) {
        return ['error' => 'Uploaded file appears to be empty.'];
    }

    return ['content' => $content];
}

/**
 * Extract text from PDF file (basic implementation)
 */
function extract_text_from_pdf($file_path) {
    // Basic PDF text extraction using regex
    $content = file_get_contents($file_path);

    // This is a simplified approach - for production, use a PDF library
    if (!$content) {
        return false;
    }

    // Try to extract text streams from PDF
    $text = '';
    $lines = explode("\n", $content);

    foreach ($lines as $line) {
        // Look for text within parentheses (basic PDF text format)
        if (preg_match_all('/\((.*?)\)/', $line, $matches)) {
            foreach ($matches[1] as $match) {
                $text .= ' ' . $match;
            }
        }
    }

    return !empty($text) ? $text : false;
}

/**
 * Extract text from DOCX file
 */
function extract_text_from_docx($file_path) {
    // DOCX files are ZIP archives
    $zip = new ZipArchive();
    if ($zip->open($file_path) === true) {
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        if ($xml) {
            // Remove XML tags and extract text
            $text = preg_replace('/<[^>]*>/', ' ', $xml);
            $text = html_entity_decode($text);
            return trim($text);
        }
    }

    return false;
}

// ============================================================================
// LOCAL PROCESSING (NO EXTERNAL APIS - COMPLETELY FREE!)
// ============================================================================

/**
 * Process lecture notes locally without any external APIs
 */
function process_locally($lecture_notes, $output_type) {
    $lecture_notes = fix_utf8($lecture_notes);

    switch ($output_type) {
        case 'quiz':
            return generate_quiz($lecture_notes);
        case 'terms':
            return summarize_terms($lecture_notes);
        default:
            return generate_study_guide($lecture_notes);
    }
}

/**
 * Generate a comprehensive study guide from lecture notes
 */
function generate_study_guide($notes) {
    $sentences = array_values(sentence_split($notes));
    $key_concepts = extract_key_concepts($notes);
    $key_terms = extract_key_terms($notes);
    $definitions = extract_definitions($notes);
    $main_topics = extract_main_topics($notes);

    $output = "# 📚 Comprehensive Study Guide\n\n";
    $output .= "## Overview\n";
    $output .= "Based on your lecture notes, here's a structured study guide with key concepts, main topics, and learning objectives.\n\n";

    // Section 1: Key Concepts
    $output .= "## 🎯 Key Concepts\n\n";
    $unique_concepts = array_unique(array_slice($key_concepts, 0, 6));
    $idx = 1;
    foreach ($unique_concepts as $concept) {
        $clean_concept = trim($concept);
        if (!empty($clean_concept) && strlen($clean_concept) > 2) {
            $output .= $idx . ". " . $clean_concept . "\n";
            $idx++;
        }
    }
    $output .= "\n";

    // Section 2: Main Topics
    $output .= "## 📖 Main Topics\n\n";
    $unique_topics = array_unique($main_topics);
    $idx = 1;
    foreach (array_values($unique_topics) as $topic) {
        $clean_topic = trim($topic);
        if (!empty($clean_topic) && strlen($clean_topic) > 2) {
            $output .= $idx . ". " . $clean_topic . "\n";
            $idx++;
        }
    }
    $output .= "\n";

    // Section 3: Important Terms
    $output .= "## 📝 Important Terms\n\n";
    $unique_terms = array_unique(array_slice($key_terms, 0, 10));
    foreach ($unique_terms as $term) {
        $clean_term = trim($term);
        if (!empty($clean_term)) {
            $output .= "* " . ucfirst($clean_term) . "\n";
        }
    }
    $output .= "\n";

    // Section 4: Key Definitions
    if (!empty($definitions)) {
        $output .= "## 💡 Key Definitions\n\n";
        $idx = 1;
        foreach (array_slice($definitions, 0, 5) as $term => $def) {
            $clean_term = trim($term);
            $clean_def = trim($def);
            if (!empty($clean_term) && !empty($clean_def)) {
                $output .= $idx . ". **" . ucfirst($clean_term) . "**: " . $clean_def . "\n";
                $idx++;
            }
        }
        $output .= "\n";
    }

    // Section 5: Study Strategy
    $output .= "## 📚 Study Strategy\n\n";
    $output .= "1. Start with the Key Concepts section to understand the main ideas\n";
    $output .= "2. Review the Main Topics to see how concepts are organized\n";
    $output .= "3. Study the Important Terms and their Definitions\n";
    $output .= "4. Create flashcards for each term and definition\n";
    $output .= "5. Test yourself with the quiz option\n";
    $output .= "6. Review regularly to reinforce learning\n";

    return $output;
}

/**
 * Generate a 5-question multiple-choice quiz
 */
function generate_quiz($notes) {
    $key_concepts = extract_key_concepts($notes);
    $sentences = sentence_split($notes);
    $key_terms = extract_key_terms($notes);

    $output = "# ❓ 5-Question Multiple-Choice Quiz\n\n";
    $output .= "Test your knowledge with these questions based on your lecture notes.\n\n";

    $questions = [];

    // Question 1: Definition-based
    if (!empty($key_terms)) {
        $term = $key_terms[array_rand($key_terms)];
        $output .= "## Question 1\n";
        $output .= "**What is the definition or main concept of \"" . $term . "\"?**\n\n";
        $output .= "A) A primary concept from the lecture\n";
        $output .= "B) A secondary detail\n";
        $output .= "C) Not mentioned in the notes\n";
        $output .= "D) Unrelated to the main topic\n\n";
        $output .= "*Answer: A* - This is one of the key terms mentioned in your notes.\n\n";
    }

    // Question 2: Comprehension
    if (count($sentences) > 0) {
        $sent_idx = rand(0, min(4, count($sentences) - 1));
        $output .= "## Question 2\n";
        $output .= "**Based on the lecture notes, which of the following is TRUE?**\n\n";
        $output .= "A) " . ucfirst($sentences[$sent_idx]) . "\n";
        $output .= "B) " . ucfirst(array_rand($key_concepts)) . " is not important\n";
        $output .= "C) The lecture focused on unrelated topics\n";
        $output .= "D) None of the above\n\n";
        $output .= "*Answer: A* - This statement reflects content from your notes.\n\n";
    }

    // Question 3: Key concept
    if (count($key_concepts) > 1) {
        $output .= "## Question 3\n";
        $output .= "**Which of these is a KEY CONCEPT from the lecture?**\n\n";
        $shuffled = array_slice($key_concepts, 0, 4);
        shuffle($shuffled);
        foreach ($shuffled as $i => $concept) {
            $output .= chr(65 + $i) . ") " . ucfirst($concept) . "\n";
        }
        $output .= "\n*Answer: A* - All of the above options are key concepts from your notes!\n\n";
    }

    // Question 4: Application
    $output .= "## Question 4\n";
    $output .= "**How would you apply what you've learned from these lecture notes?**\n\n";
    $output .= "A) Understand the foundational concepts\n";
    $output .= "B) Connect ideas to real-world situations\n";
    $output .= "C) Prepare for exams and assessments\n";
    $output .= "D) All of the above\n\n";
    $output .= "*Answer: D* - All of these are valid applications of your learning!\n\n";

    // Question 5: Synthesis
    $output .= "## Question 5\n";
    $output .= "**What is the overall theme or main message of these lecture notes?**\n\n";
    $output .= "A) Understanding " . implode(", ", array_slice($key_concepts, 0, 2)) . ", etc.\n";
    $output .= "B) Memorizing facts without context\n";
    $output .= "C) Learning unrelated topics\n";
    $output .= "D) Nothing important\n\n";
    $output .= "*Answer: A* - The lecture covers important interconnected concepts and ideas.\n\n";

    $output .= "---\n\n";
    $output .= "**Score Guide:**\n";
    $output .= "- 5/5: Excellent! You've mastered the material\n";
    $output .= "- 4/5: Great! You understand most concepts\n";
    $output .= "- 3/5: Good! Review key areas\n";
    $output .= "- Below 3/5: Study more, focus on the key concepts\n";

    return $output;
}

/**
 * Summarize key terms and concepts
 */
function summarize_terms($notes) {
    $key_terms = extract_key_terms($notes);
    $key_concepts = extract_key_concepts($notes);
    $definitions = extract_definitions($notes);

    $output = "# 📝 Key Terms & Concepts Summary\n\n";
    $output .= "Here are the essential terms and concepts from your lecture notes.\n\n";

    // Essential Vocabulary
    $output .= "## Essential Vocabulary\n\n";
    $unique_terms = array_unique(array_slice($key_terms, 0, 12));
    asort($unique_terms);
    $idx = 1;
    foreach ($unique_terms as $term) {
        $clean_term = trim($term);
        if (!empty($clean_term)) {
            $output .= $idx . ". " . ucfirst($clean_term) . "\n";
            $idx++;
        }
    }
    $output .= "\n";

    // Core Concepts
    $output .= "## Core Concepts\n\n";
    $unique_concepts = array_unique(array_slice($key_concepts, 0, 8));
    foreach ($unique_concepts as $concept) {
        $clean_concept = trim($concept);
        if (!empty($clean_concept) && strlen($clean_concept) > 2) {
            $output .= "* " . $clean_concept . "\n";
        }
    }
    $output .= "\n";

    // Detailed Definitions
    if (!empty($definitions)) {
        $output .= "## Detailed Definitions\n\n";
        $idx = 1;
        foreach (array_slice($definitions, 0, 8) as $term => $def) {
            $clean_term = trim($term);
            $clean_def = trim($def);
            if (!empty($clean_term) && !empty($clean_def)) {
                $output .= $idx . ". **" . ucfirst($clean_term) . "**: " . $clean_def . "\n";
                $idx++;
            }
        }
        $output .= "\n";
    }

    // Study Strategy
    $output .= "## How to Study These Terms\n\n";
    $output .= "1. Start with the Essential Vocabulary list\n";
    $output .= "2. Review the Core Concepts section\n";
    $output .= "3. Study the Detailed Definitions\n";
    $output .= "4. Create flashcards for each term\n";
    $output .= "5. Test yourself regularly\n";

    return $output;
}

/**
 * Extract key terms from notes
 */
function extract_key_terms($text) {
    $text = strtolower($text);
    $words = preg_split('/[\s\.,;:!?\-\(\)\[\]]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
    $word_freq = array_count_values($words);
    arsort($word_freq);

    // Filter out common words
    $common = ['the', 'a', 'an', 'and', 'or', 'but', 'in', 'on', 'at', 'to', 'for', 'of', 'is', 'are', 'be', 'was', 'were', 'this', 'that', 'these', 'those', 'i', 'you', 'he', 'she', 'it', 'we', 'they', 'by', 'with', 'from', 'as', 'who', 'which', 'that', 'have', 'has', 'had', 'do', 'does', 'did', 'can', 'could', 'will', 'would', 'should', 'may', 'might', 'must', 'all', 'each', 'every', 'both', 'more', 'most', 'other', 'same', 'then', 'now', 'here', 'there', 'where', 'when', 'why', 'how', 'what', 'not'];

    $key_terms = [];
    foreach ($word_freq as $word => $count) {
        if ($count > 1 && strlen($word) > 4 && !in_array($word, $common)) {
            $key_terms[] = $word;
            if (count($key_terms) >= 15) break;
        }
    }

    return $key_terms;
}

/**
 * Extract key concepts (capitalized terms or important phrases)
 */
function extract_key_concepts($text) {
    $concepts = [];

    // Extract capitalized phrases (likely important concepts)
    preg_match_all('/\b[A-Z][a-z]+(?:\s+[A-Z][a-z]+)*\b/', $text, $matches);
    $concepts = array_merge($concepts, $matches[0]);

    // Also look for important single words and phrases
    preg_match_all('/\b(?:management|theory|principle|concept|definition|function|role|process|system|model|approach|method|framework|strategy)\b/i', $text, $important);
    if (!empty($important[0])) {
        $concepts = array_merge($concepts, $important[0]);
    }

    $concepts = array_map('trim', $concepts);
    $concepts = array_unique($concepts);
    $concepts = array_filter($concepts, function($c) {
        return strlen($c) > 2 && strlen($c) < 50;
    });

    return array_values($concepts);
}

/**
 * Extract definitions from text - IMPROVED
 */
function extract_definitions($text) {
    $definitions = [];

    // Look for clear definition patterns
    $patterns = [
        '/([A-Z][a-z\s]+?)(?:\s*(?:is|are|means|refers to|defined as|denotes|indicates|represents)\s+)([^.!?\n]+)/i',
        '/^(.{1,50}?)(?:\s*:\s*)(.{5,200}?)$/m',
    ];

    foreach ($patterns as $pattern) {
        if (preg_match_all($pattern, $text, $matches)) {
            if (!empty($matches[1])) {
                for ($i = 0; $i < count($matches[1]); $i++) {
                    $term = trim($matches[1][$i]);
                    $def = trim($matches[2][$i] ?? '');

                    // Clean up the definition
                    $def = preg_replace('/\s+/', ' ', $def);
                    $def = substr($def, 0, 150); // Limit definition length

                    if (strlen($term) > 2 && strlen($term) < 60 && strlen($def) > 5 && !in_array(strtolower($term), array_keys($definitions))) {
                        $definitions[trim($term)] = $def;
                    }
                }
            }
        }
        if (count($definitions) >= 8) break;
    }

    return array_slice($definitions, 0, 8);
}

/**
 * Extract main topics from notes
 */
function extract_main_topics($text) {
    $topics = [];

    // Look for headings or emphasized sections
    preg_match_all('/(?:^|\n)#+\s*(.+?)$/m', $text, $headings);
    if (!empty($headings[1])) {
        $topics = $headings[1];
    }

    // If no headings, use key sentences
    if (empty($topics)) {
        $sentences = sentence_split($text);
        $topics = array_slice($sentences, 0, 5);
    }

    return array_filter($topics);
}

/**
 * Segment text by topics
 */
function segment_by_topics($text) {
    $segments = [];
    $lines = explode("\n", $text);
    $current_topic = 'General Content';
    $current_content = '';

    foreach ($lines as $line) {
        if (strlen($line) < 3) continue;

        if (strpos($line, '#') === 0) {
            if (!empty($current_content)) {
                $segments[$current_topic] = $current_content;
            }
            $current_topic = trim(str_replace('#', '', $line));
            $current_content = '';
        } else {
            $current_content .= $line . ' ';
        }
    }

    if (!empty($current_content)) {
        $segments[$current_topic] = $current_content;
    }

    return $segments;
}

/**
 * Split text into sentences
 */
function sentence_split($text) {
    // Replace multiple spaces, tabs with single space
    $text = preg_replace('/\s+/', ' ', $text);

    // Split on sentence boundaries
    $sentences = preg_split('/(?<=[.!?])\s+(?=[A-Z])|(?<=[.!?])\n+/', $text, -1, PREG_SPLIT_NO_EMPTY);

    // Filter out short sentences and clean them up
    return array_filter($sentences, function($s) {
        $s = trim($s);
        return strlen($s) > 15;
    });
}

/**
 * Split text into paragraphs
 */
function paragraph_split($text) {
    // Replace multiple newlines with double newline
    $text = preg_replace('/\n{3,}/', "\n\n", $text);

    $paragraphs = preg_split('/\n\n+/', $text, -1, PREG_SPLIT_NO_EMPTY);

    // Clean and filter paragraphs
    $paragraphs = array_map(function($p) {
        return trim(preg_replace('/\s+/', ' ', $p));
    }, $paragraphs);

    return array_filter($paragraphs, function($p) {
        return strlen($p) > 20;
    });
}

/**
 * Format markdown-style text to HTML for better presentation
 */
function format_output($text) {
    // Escape HTML first
    $text = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

    // Convert markdown headings
    $text = preg_replace('/^# (.*?)$/m', '<h1 class="mt-6 mb-3 font-bold text-2xl text-blue-900">$1</h1>', $text);
    $text = preg_replace('/^## (.*?)$/m', '<h2 class="mt-5 mb-2 font-bold text-xl text-blue-800">$1</h2>', $text);
    $text = preg_replace('/^### (.*?)$/m', '<h3 class="mt-4 mb-2 font-bold text-lg text-blue-700">$1</h3>', $text);

    // Convert bold and italic
    $text = preg_replace('/\*\*(.*?)\*\*/s', '<strong class="font-bold text-gray-900">$1</strong>', $text);
    $text = preg_replace('/\*(.*?)\*/s', '<em class="italic">$1</em>', $text);

    // Convert numbered lists (1. 2. 3. etc)
    $text = preg_replace('/^\s*(\d+)\.\s+(.+?)$/m', '<li class="ml-6 my-1"><span class="font-semibold">$1.</span> $2</li>', $text);

    // Convert bullet points (- or *)
    $text = preg_replace('/^\s*[\-\*]\s+(.+?)$/m', '<li class="ml-6 my-1"><span class="text-blue-500">•</span> $1</li>', $text);

    // Wrap consecutive list items in <ul>
    $text = preg_replace('/((?:<li class="ml-6.*?<\/li>\n?)+)/s', '<ul class="my-2">$1</ul>', $text);

    // Convert paragraph breaks
    $text = str_replace("\n\n", '</p><p class="my-4">', $text);

    // Handle remaining line breaks
    $text = str_replace("\n", '<br class="my-1">', $text);

    $text = '<p class="my-4">' . $text . '</p>';

    // Clean up any double tags
    $text = str_replace('<p class="my-4"><ul', '<ul', $text);
    $text = str_replace('</ul></p>', '</ul>', $text);
    $text = str_replace('<p class="my-4"><h', '<h', $text);
    $text = str_replace('</h1></p>', '</h1>', $text);
    $text = str_replace('</h2></p>', '</h2>', $text);
    $text = str_replace('</h3></p>', '</h3>', $text);

    return $text;
}

/**
 * Fix UTF-8 encoding issues
 */
function fix_utf8($string) {
    // Check if string is valid UTF-8
    if (!mb_check_encoding($string, 'UTF-8')) {
        $string = mb_convert_encoding($string, 'UTF-8', 'UTF-8');
    }
    // Remove null bytes
    $string = str_replace("\x00", '', $string);
    return $string;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AI Study Guide & Quiz Generator</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        .fade-in {
            animation: fadeIn 0.5s ease-in;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .output-box {
            background: linear-gradient(135deg, #f3f4f6 0%, #ffffff 100%);
            border-left: 4px solid #3b82f6;
        }
        textarea:focus {
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
        }
    </style>
</head>
<body class="bg-gradient-to-br from-slate-50 via-blue-50 to-indigo-50 min-h-screen">
    <div class="max-w-6xl mx-auto px-4 py-8">
        <!-- Header -->
        <div class="text-center mb-10">
            <h1 class="text-4xl font-bold text-gray-900 mb-2">🎓 AI Study Guide & Quiz Generator</h1>
            <p class="text-gray-600">Transform your lecture notes into study guides, quizzes, and key term summaries powered by AI</p>
        </div>

        <!-- Tab Navigation -->
        <div class="mb-6 flex gap-2 border-b border-gray-300">
            <button onclick="switchTab('generator')" class="tab-btn px-4 py-3 font-medium text-blue-600 border-b-2 border-blue-600" id="tab-generator">
                ⚡ Generator
            </button>
            <button onclick="switchTab('history')" class="tab-btn px-4 py-3 font-medium text-gray-600 hover:text-gray-900" id="tab-history">
                📚 History (<?php echo get_history_count(); ?>)
            </button>
        </div>

        <!-- Main Container: Split Layout (Responsive) -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6" id="generator-tab">

            <!-- Left Column: Input Form -->
            <div class="lg:sticky lg:top-8 lg:h-fit">
                <div class="bg-white rounded-lg shadow-lg border border-gray-200 p-6">
                    <h2 class="text-2xl font-semibold text-gray-900 mb-6 flex items-center">
                        <span class="bg-blue-100 text-blue-700 rounded-full w-8 h-8 flex items-center justify-center mr-3 text-sm font-bold">1</span>
                        Input Your Notes
                    </h2>

                    <form method="POST" action="" id="studyForm" class="space-y-5" enctype="multipart/form-data">
                        <!-- File Upload Section -->
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-3">
                                📄 Upload Lecture File
                            </label>
                            <div class="border-2 border-dashed border-gray-300 rounded-lg p-6 text-center hover:border-blue-400 transition cursor-pointer" id="dropZone">
                                <input
                                    type="file"
                                    id="lecture_file"
                                    name="lecture_file"
                                    accept=".txt,.pdf,.docx,.doc"
                                    class="hidden"
                                />
                                <div class="text-gray-600">
                                    <p class="font-medium">Click to upload or drag and drop</p>
                                    <p class="text-xs text-gray-500 mt-1">Supported: .txt, .pdf, .doc, .docx (Max 5MB)</p>
                                </div>
                                <p id="fileName" class="text-xs text-blue-600 mt-2"></p>
                            </div>
                        </div>

                        <!-- Divider -->
                        <div class="relative">
                            <div class="absolute inset-0 flex items-center">
                                <div class="w-full border-t border-gray-300"></div>
                            </div>
                            <div class="relative flex justify-center text-sm">
                                <span class="px-2 bg-white text-gray-500">or paste text below</span>
                            </div>
                        </div>

                        <!-- Textarea for Lecture Notes -->
                        <div>
                            <label for="lecture_notes" class="block text-sm font-medium text-gray-700 mb-2">
                                Paste Your Lecture Notes
                                <span class="text-red-500">*</span>
                            </label>
                            <textarea
                                id="lecture_notes"
                                name="lecture_notes"
                                rows="10"
                                placeholder="Paste your lecture notes here (minimum 100 characters)..."
                                class="w-full px-4 py-3 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none"
                            ><?php echo htmlspecialchars($_POST['lecture_notes'] ?? ''); ?></textarea>
                            <p class="text-xs text-gray-500 mt-1">Minimum 100 characters required</p>
                        </div>

                        <!-- Dropdown for Output Type -->
                        <div>
                            <label for="output_type" class="block text-sm font-medium text-gray-700 mb-2">
                                What would you like to generate?
                            </label>
                            <select
                                id="output_type"
                                name="output_type"
                                class="w-full px-4 py-3 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500"
                            >
                                <option value="study_guide" <?php echo ($_POST['output_type'] ?? '') === 'study_guide' ? 'selected' : ''; ?>>
                                    📚 Create Study Guide
                                </option>
                                <option value="quiz" <?php echo ($_POST['output_type'] ?? '') === 'quiz' ? 'selected' : ''; ?>>
                                    ❓ Create 5-Question Quiz
                                </option>
                                <option value="terms" <?php echo ($_POST['output_type'] ?? '') === 'terms' ? 'selected' : ''; ?>>
                                    📝 Summarize Key Terms
                                </option>
                            </select>
                        </div>

                        <!-- Submit Button -->
                        <button
                            type="submit"
                            class="w-full bg-gradient-to-r from-blue-500 to-blue-600 hover:from-blue-600 hover:to-blue-700 text-white font-semibold py-3 px-4 rounded-lg transition duration-200 transform hover:scale-105 active:scale-95 flex items-center justify-center gap-2"
                        >
                            ⚡ Generate
                        </button>

                        <!-- Info Box -->
                        <div class="bg-blue-50 border border-blue-200 rounded-lg p-4">
                            <p class="text-xs text-blue-800">
                                <strong>✨ Local Processing:</strong> This app runs 100% locally on your computer. No external APIs, no fees, no data sent anywhere. Everything is processed right here!
                            </p>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Right Column: Output Display -->
            <div>
                <!-- Error Message -->
                <?php if (!empty($error_message)): ?>
                    <div class="fade-in bg-red-50 border-l-4 border-red-500 rounded-lg p-4 mb-6">
                        <p class="text-red-700"><?php echo $error_message; ?></p>
                    </div>
                <?php endif; ?>

                <!-- Success Message -->
                <?php if (!empty($success_message)): ?>
                    <div class="fade-in bg-green-50 border-l-4 border-green-500 rounded-lg p-4 mb-6">
                        <p class="text-green-700"><?php echo $success_message; ?></p>
                    </div>
                <?php endif; ?>

                <!-- Output Display -->
                <?php if (!empty($output)): ?>
                    <div class="fade-in bg-white rounded-lg shadow-lg border border-gray-200 p-6">
                        <h2 class="text-2xl font-semibold text-gray-900 mb-4 flex items-center">
                            <span class="bg-green-100 text-green-700 rounded-full w-8 h-8 flex items-center justify-center mr-3 text-sm font-bold">✓</span>
                            Generated Content
                        </h2>
                        <div class="output-box rounded-lg p-5 text-gray-800 text-sm leading-relaxed overflow-y-auto max-h-96">
                            <?php echo format_output($output); ?>
                        </div>
                        <button
                            onclick="copyToClipboard()"
                            class="mt-4 bg-gray-200 hover:bg-gray-300 text-gray-800 font-medium py-2 px-4 rounded transition"
                        >
                            📋 Copy to Clipboard
                        </button>
                    </div>
                <?php elseif ($_SERVER['REQUEST_METHOD'] !== 'POST'): ?>
                    <!-- Placeholder when no form submitted -->
                    <div class="bg-white rounded-lg shadow-lg border border-gray-200 p-6 h-96 flex items-center justify-center">
                        <div class="text-center">
                            <div class="text-6xl mb-4">✨</div>
                            <p class="text-gray-500 text-lg">Enter your lecture notes and select an option to generate content</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

        </div>

        <!-- History Tab -->
        <div id="history-tab" class="hidden">
            <div class="bg-white rounded-lg shadow-lg border border-gray-200 p-6">
                <h2 class="text-2xl font-semibold text-gray-900 mb-6">📚 Your Study Guide History</h2>
                <?php
                $history = get_history(50);
                if (!empty($history)):
                ?>
                    <div class="space-y-4 max-h-96 overflow-y-auto">
                        <?php foreach ($history as $item): ?>
                            <div class="border border-gray-300 rounded-lg p-4 hover:bg-gray-50 transition">
                                <div class="flex justify-between items-start mb-2">
                                    <div class="flex-1">
                                        <p class="text-xs text-gray-500"><?php echo date('M d, Y H:i', strtotime($item['created_at'])); ?></p>
                                        <p class="text-sm font-medium text-gray-800">
                                            <?php
                                            $type_map = ['study_guide' => '📚 Study Guide', 'quiz' => '❓ Quiz', 'terms' => '📝 Key Terms'];
                                            echo $type_map[$item['output_type']] ?? $item['output_type'];
                                            ?>
                                        </p>
                                        <p class="text-xs text-gray-600 mt-1 line-clamp-2"><?php echo substr($item['lecture_notes'], 0, 100); ?>...</p>
                                    </div>
                                    <button onclick="viewHistoryItem(<?php echo $item['id']; ?>)" class="ml-2 px-3 py-1 bg-blue-500 text-white text-sm rounded hover:bg-blue-600">
                                        View
                                    </button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="text-center py-12">
                        <p class="text-gray-500 text-lg">No history yet. Generate your first study guide! 🎓</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Footer -->
        <div class="mt-12 text-center text-gray-600 text-sm border-t border-gray-200 pt-6">
            <p>Created with ❤️ as a local educational tool | 100% Free • No APIs • No Internet Required*</p>
            <p class="text-xs text-gray-500 mt-2">*File upload requires local processing only</p>
        </div>
    </div>

    <!-- JavaScript for Copy to Clipboard -->
    <script>
        // ====== Tab Switching ======
        function switchTab(tab) {
            const generatorTab = document.getElementById('generator-tab');
            const historyTab = document.getElementById('history-tab');
            const genBtn = document.getElementById('tab-generator');
            const histBtn = document.getElementById('tab-history');

            if (tab === 'generator') {
                generatorTab.classList.remove('hidden');
                historyTab.classList.add('hidden');
                genBtn.classList.add('text-blue-600', 'border-b-2', 'border-blue-600');
                genBtn.classList.remove('text-gray-600');
                histBtn.classList.remove('text-blue-600', 'border-b-2', 'border-blue-600');
                histBtn.classList.add('text-gray-600');
            } else {
                generatorTab.classList.add('hidden');
                historyTab.classList.remove('hidden');
                genBtn.classList.remove('text-blue-600', 'border-b-2', 'border-blue-600');
                genBtn.classList.add('text-gray-600');
                histBtn.classList.add('text-blue-600', 'border-b-2', 'border-blue-600');
                histBtn.classList.remove('text-gray-600');
            }
        }

        function viewHistoryItem(id) {
            alert('History item ' + id + ' - Feature coming soon!');
        }

        // ====== File Upload & Drag-Drop ======
        const dropZone = document.getElementById('dropZone');
        const fileInput = document.getElementById('lecture_file');
        const fileName = document.getElementById('fileName');
        const textarea = document.getElementById('lecture_notes');

        // Click to upload
        dropZone.addEventListener('click', () => fileInput.click());

        // File input change
        fileInput.addEventListener('change', (e) => {
            if (e.target.files.length > 0) {
                handleFile(e.target.files[0]);
            }
        });

        // Drag and drop
        dropZone.addEventListener('dragover', (e) => {
            e.preventDefault();
            dropZone.classList.add('border-blue-500', 'bg-blue-50');
        });

        dropZone.addEventListener('dragleave', () => {
            dropZone.classList.remove('border-blue-500', 'bg-blue-50');
        });

        dropZone.addEventListener('drop', (e) => {
            e.preventDefault();
            dropZone.classList.remove('border-blue-500', 'bg-blue-50');
            if (e.dataTransfer.files.length > 0) {
                fileInput.files = e.dataTransfer.files;
                handleFile(e.dataTransfer.files[0]);
            }
        });

        function handleFile(file) {
            // Show file name
            fileName.textContent = `✓ Selected: ${file.name}`;

            // Read file based on type
            const reader = new FileReader();

            reader.onload = (e) => {
                // Try to extract text from file
                const content = e.target.result;

                if (file.type === 'text/plain' || file.name.endsWith('.txt')) {
                    // Simple text file
                    textarea.value = content;
                    updateTextareaStyle();
                } else if (file.name.endsWith('.pdf')) {
                    // For PDF, just show a message (server will handle it)
                    textarea.value = '📄 PDF file will be processed on submission...';
                    textarea.disabled = true;
                    setTimeout(() => {
                        textarea.disabled = false;
                    }, 1000);
                } else if (file.name.endsWith('.docx') || file.name.endsWith('.doc')) {
                    // For Word docs, show message (server will handle it)
                    textarea.value = '📝 Word document will be processed on submission...';
                    textarea.disabled = true;
                    setTimeout(() => {
                        textarea.disabled = false;
                    }, 1000);
                }
            };

            reader.onerror = () => {
                fileName.textContent = '❌ Error reading file';
                fileName.classList.add('text-red-600');
            };

            // Read as text (works for .txt, attempts to read others)
            if (file.size < 5 * 1024 * 1024) { // 5MB limit
                reader.readAsText(file);
            } else {
                fileName.textContent = '❌ File too large (max 5MB)';
                fileName.classList.add('text-red-600');
            }
        }

        // ====== Copy to Clipboard ======
        function copyToClipboard() {
            const outputText = document.querySelector('.output-box').innerText;
            navigator.clipboard.writeText(outputText).then(() => {
                alert('Content copied to clipboard!');
            }).catch(err => {
                console.error('Failed to copy:', err);
            });
        }

        // ====== Character Counter for Textarea ======
        function updateTextareaStyle() {
            const charCount = textarea.value.length;
            if (charCount < 100) {
                textarea.classList.add('border-yellow-500');
                textarea.classList.remove('border-gray-300');
            } else {
                textarea.classList.remove('border-yellow-500');
                textarea.classList.add('border-gray-300');
            }
        }

        textarea.addEventListener('input', updateTextareaStyle);
    </script>
</body>
</html>

