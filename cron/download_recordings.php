<?php
require_once __DIR__ . '/../vendor/autoload.php';

use AmoCRM\Client\AmoCRMApiClient;
use AmoCRM\Client\LongLivedAccessToken;

// Конфигурация (дублируйте из webhook)
define('CRM_DOMAIN', 'kraftcompany.amocrm.ru');
define('ACCESS_TOKEN', 'eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiIsImp0aSI6ImZjMDY5NWMwYjI2ZDk1NTI5NjU4OGI5YWI1ZGY2NGI1NjQ2OWM2ZWM4ZTg4NjVmNjdlODM3MjA4NWU3MzliYTIyNTg2OGNkODMzNzI5Mjc1In0.eyJhdWQiOiIxNjMxYjFkMi05NTA1LTQyNGMtYjdmYy01ZjljNDdiNDU5OWEiLCJqdGkiOiJmYzA2OTVjMGIyNmQ5NTUyOTY1ODhiOWFiNWRmNjRiNTY0NjljNmVjOGU4ODY1ZjY3ZTgzNzIwODVlNzM5YmEyMjU4NjhjZDgzMzcyOTI3NSIsImlhdCI6MTc1NzY3MDg0MCwibmJmIjoxNzU3NjcwODQwLCJleHAiOjE5MTU0MDE2MDAsInN1YiI6IjEyNDEwMDcwIiwiZ3JhbnRfdHlwZSI6IiIsImFjY291bnRfaWQiOjMxODIwNjYyLCJiYXNlX2RvbWFpbiI6ImFtb2NybS5ydSIsInZlcnNpb24iOjIsInNjb3BlcyI6WyJjcm0iLCJmaWxlcyIsImZpbGVzX2RlbGV0ZSIsIm5vdGlmaWNhdGlvbnMiLCJwdXNoX25vdGlmaWNhdGlvbnMiXSwidXNlcl9mbGFncyI6MCwiaGFzaF91dWlkIjoiMGY5YjU5YTAtNzMxZi00MzYxLTljMDItNTA2ZTFmNDQwODlkIiwiYXBpX2RvbWFpbiI6ImFwaS1iLmFtb2NybS5ydSJ9.Ahovm3FwldiY4BBd8mLL9OHPzhVX3TIy8JFZ-5SNruaZjtydckVTHEdYF_Fyp0gE_lD_JFN_8DG-OTZB0jHuVfZ8Eb3z2jCCr9WuziqbFyKKcJIJhlgBL5paEYzRFNSMENfnggUX-3_RgpqPuNZ45xTyr1yKplh64D8zIr_dqYKAoJxE88geQ-NUAKgZWa_o2P5JXYw4T8e-jNv9smbLK7y0TSpcSpKJbT5SwUwJYrcZpo7JXNQnLYEIES_77j_A4A9YIutrQoAp-6LQFSRHs1m8yVkWPKPYVke2zFTUd7T-qxOVtWTy3aCCnt0ABZXxmbi1A_TafJ6BCoKNjXi-yg');
define('MTS_API_URL', 'https://aa.mts.ru/api/v5/records/getfile');
define('YOUR_API_KEY', '7BsWLzh6fhBGn7aKISgDmUlLOstMpGx0VlIEHc9IGWEz2SCNs6PTnmCVlsiyCgEzx3kopkRrSTb78905UW5aGD');
define('UNVERSAL_PHONE', '9128566970');

$logFile = __DIR__ . '/log.txt';
$queueFile = __DIR__ . '/recording_queue.json';

// Инициализация amoCRM клиента
$apiClient = new AmoCRMApiClient();
$longLivedAccessToken = new LongLivedAccessToken(ACCESS_TOKEN);
$apiClient->setAccessToken($longLivedAccessToken)->setAccountBaseDomain(CRM_DOMAIN);

logMessage('Cron script started');

$queue = file_exists($queueFile) ? json_decode(file_get_contents($queueFile), true) : [];
$processed = [];
$minAge = 300; // 5 минут в секундах
$currentTime = time();

foreach ($queue as $index => $task) {
    if (!is_array($task) || empty($task['callId']) || empty($task['leadId'])) {
        $processed[] = $index;
        continue;
    }

    if (($currentTime - $task['createdAt']) < $minAge) {
        logMessage("Task too young, skipping", ['callId' => $task['callId']]);
        continue; // Задача слишком свежая, пропускаем
    }

    // Проверяем количество попыток (добавляем поле attempts в задачу при сохранении в webhook)
    $attempts = $task['attempts'] ?? 0;
    if ($attempts >= 3) {
        logMessage("Max attempts reached, skipping task", $task);
        $processed[] = $index;
        continue;
    }

    try {
        // Запрос записи через API МТС
        $apiKey = YOUR_API_KEY;
        $callId = $task['callId'];
        $leadId = $task['leadId'];

        $url = MTS_API_URL
            . '?Phone=' . urlencode(UNVERSAL_PHONE)
            . '&SeqId=' . urlencode($callId)
            . '&Type=mp3&Side=AB';

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);

        // Заголовки: Accept и Authorization: Api-Key <key>
        $headers = [
            'Accept: audio/mpeg',
            'Authorization: Api-Key ' . $apiKey,
        ];
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $audioContent = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($audioContent === false) {
            $err = curl_error($ch);
            curl_close($ch);
            logMessage("cURL error while requesting recording: $err");
            throw new Exception("cURL error while requesting recording: $err");
        }

        curl_close($ch);

        if ($httpCode !== 200 || empty($audioContent)) {
            logMessage("Failed to download recording for Phone: UNVERSAL_PHONE, SeqId: $callId, HTTP Code: $httpCode");
            throw new Exception("Failed to download recording for Phone: UNVERSAL_PHONE, SeqId: $callId, HTTP Code: $httpCode");
        }

        // Сохраняем во временный файл
        $tempFileBase = tempnam(__DIR__, 'mts_call_');
        $tempFile = $tempFileBase . '.mp3';
        if (file_put_contents($tempFile, $audioContent) === false) {
            logMessage("Failed to write audio to temporary file: $tempFile");
            throw new Exception("Failed to write audio to temporary file: $tempFile");
        }

        // Прикрепляем запись к сделке
        // Создание сессии загрузки
        $driveUrl = getDriveUrlCurl();
        $ch = curl_init($driveUrl . '/v1.0/sessions');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . ACCESS_TOKEN,
            'Content-Type: application/json'
        ]);
        $fileSize = filesize($tempFile);
        $data = json_encode([
            'file_name' => "call_recording_$callId.mp3",
            'file_size' => $fileSize,
            'content_type' => 'audio/mpeg'
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        $response = json_decode(curl_exec($ch), true);
        curl_close($ch);

        if (isset($response['session_id']) && isset($response['upload_url'])) {
            $sessionId = $response['session_id'];
            $uploadUrl = $response['upload_url'];

            // Загрузка файла
            $ch = curl_init($uploadUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . ACCESS_TOKEN,
                'Content-Type: audio/mpeg'
            ]);
            curl_setopt($ch, CURLOPT_POSTFIELDS, file_get_contents($tempFile));
            $uploadResponse = json_decode(curl_exec($ch), true);
            curl_close($ch);

            if (isset($uploadResponse['uuid'])) {
                $fileUuid = $uploadResponse['uuid'];

                // Привязка файла к сделке
                $crmDomain = CRM_DOMAIN;
                $ch = curl_init("https://{$crmDomain}/api/v4/leads/{$leadId}/files");
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'Authorization: Bearer ' . ACCESS_TOKEN,
                    'Content-Type: application/json'
                ]);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([['file_uuid' => $fileUuid]]));
                $attachResponse = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($httpCode === 202) {
                    logMessage("Recording attached to lead ID: {$leadId}, File UUID: {$fileUuid}");
                } else {
                    logMessage("Failed to attach recording to lead ID: {$leadId}, HTTP Code: {$httpCode}");
                    throw new Exception("Failed to attach recording");
                }
            } else {
                logMessage("Failed to upload file, no UUID returned");
                throw new Exception("Failed to upload file");
            }
        } else {
            logMessage("Failed to create upload session");
            throw new Exception("Failed to create upload session");
        }

        $wasSuccessful = true;

    } catch (\Exception $e) {
        $task['attempts'] = ($attempts ?? 0) + 1;
        $backoff = min(30 * pow(2, $task['attempts'] - 1), 3600); // cap 1 час
        $task['nextAttempt'] = time() + $backoff;
        $task['lastError'] = $e->getMessage();
        $queue[$index] = $task;
        logMessage("Error attaching recording", $e->getMessage());
    }
    finally {
        if ($wasSuccessful && !empty($tempFile) && file_exists($tempFile)) {
            if (@unlink($tempFile)) {
                logMessage("Temp file removed", $tempFile);
                if(file_exists($tempFileBase)) {
                    @unlink($tempFileBase);
                }
            } else {
                logMessage("Failed to unlink temp file", error_get_last());
            }
        }
        if ($wasSuccessful) {
            $processed[] = $index;
        }
    }
}

// Сохраняем обновлённую очередь (удаляем обработанные)
if (!empty($processed)) {
    $newQueue = [];
    foreach ($queue as $index => $task) {
        if (!in_array($index, $processed)) {
            $newQueue[] = $task;
        }
    }
    file_put_contents($queueFile, json_encode($newQueue));
    logMessage("Processed " . count($processed) . " tasks");
}

function getDriveUrlCurl(): ?string {
    // Ожидается, что CRM_DOMAIN и ACCESS_TOKEN определены как константы
    $crmDomain = defined('CRM_DOMAIN') ? CRM_DOMAIN : null;
    $accessToken = defined('ACCESS_TOKEN') ? ACCESS_TOKEN : null;
    if (!$crmDomain || !$accessToken) {
        if (function_exists('logMessage')) logMessage('getDriveUrlCurl: CRM_DOMAIN or ACCESS_TOKEN not defined');
        return null;
    }

    $url = "https://{$crmDomain}/api/v4/account?with=drive_url";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Accept: application/json',
            'User-Agent: mts-to-amocrm/1.0'
        ],
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $respBody = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($respBody === false || $curlErr) {
        if (function_exists('logMessage')) logMessage('getDriveUrlCurl: cURL error', $curlErr);
        return null;
    }

    if ($httpCode !== 200) {
        if (function_exists('logMessage')) logMessage("getDriveUrlCurl: unexpected HTTP code {$httpCode}", $respBody);
        return null;
    }

    $data = json_decode($respBody, true);
    if (!is_array($data)) {
        if (function_exists('logMessage')) logMessage('getDriveUrlCurl: invalid JSON response', $respBody);
        return null;
    }

    // Попробуем найти drive_url в возможных местах структуры ответа
    if (!empty($data['drive_url']) && is_string($data['drive_url'])) {
        return $data['drive_url'];
    }

    if (!empty($data['_embedded']['items'][0]['drive_url'])) {
        return $data['_embedded']['items'][0]['drive_url'];
    }

    if (!empty($data['_embedded']['accounts'][0]['drive_url'])) {
        return $data['_embedded']['accounts'][0]['drive_url'];
    }

    // Ещё один возможный путь (иногда структура отличается)
    if (!empty($data['_embedded']['items'][0]['_embedded']['accounts'][0]['drive_url'])) {
        return $data['_embedded']['items'][0]['_embedded']['accounts'][0]['drive_url'];
    }

    if (function_exists('logMessage')) logMessage('getDriveUrlCurl: drive_url not found in account response', $data);
    return null;
}

// Функция logMessage() — используйте вашу версию из webhook
function logMessage($message, $data = null)
{
    global $logFile;
    $timestamp = "[" . date('Y-m-d H:i:s') . "] ";

    $logContent = $timestamp . $message . "\n";

    if ($data !== null) {
        if (is_array($data) || is_object($data)) {
            $logContent .= json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        } else {
            $logContent .= $data . "\n";
        }
    }

    $logContent .= "--------------------------------------------------\n";

    file_put_contents($logFile, $logContent, FILE_APPEND);
}
?>