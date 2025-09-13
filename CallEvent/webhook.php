<?php
require '../vendor/autoload.php';

use AmoCRM\Client\AmoCRMApiClient;
use AmoCRM\Client\LongLivedAccessToken;
use AmoCRM\Filters\ContactsFilter;
use AmoCRM\Filters\LeadsFilter;

$logFile = __DIR__ . '/log.txt';

// Конфигурация
define('CRM_DOMAIN', 'kraftcompany.amocrm.ru');
define('ACCESS_TOKEN', 'eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiIsImp0aSI6ImZjMDY5NWMwYjI2ZDk1NTI5NjU4OGI5YWI1ZGY2NGI1NjQ2OWM2ZWM4ZTg4NjVmNjdlODM3MjA4NWU3MzliYTIyNTg2OGNkODMzNzI5Mjc1In0.eyJhdWQiOiIxNjMxYjFkMi05NTA1LTQyNGMtYjdmYy01ZjljNDdiNDU5OWEiLCJqdGkiOiJmYzA2OTVjMGIyNmQ5NTUyOTY1ODhiOWFiNWRmNjRiNTY0NjljNmVjOGU4ODY1ZjY3ZTgzNzIwODVlNzM5YmEyMjU4NjhjZDgzMzcyOTI3NSIsImlhdCI6MTc1NzY3MDg0MCwibmJmIjoxNzU3NjcwODQwLCJleHAiOjE5MTU0MDE2MDAsInN1YiI6IjEyNDEwMDcwIiwiZ3JhbnRfdHlwZSI6IiIsImFjY291bnRfaWQiOjMxODIwNjYyLCJiYXNlX2RvbWFpbiI6ImFtb2NybS5ydSIsInZlcnNpb24iOjIsInNjb3BlcyI6WyJjcm0iLCJmaWxlcyIsImZpbGVzX2RlbGV0ZSIsIm5vdGlmaWNhdGlvbnMiLCJwdXNoX25vdGlmaWNhdGlvbnMiXSwidXNlcl9mbGFncyI6MCwiaGFzaF91dWlkIjoiMGY5YjU5YTAtNzMxZi00MzYxLTljMDItNTA2ZTFmNDQwODlkIiwiYXBpX2RvbWFpbiI6ImFwaS1iLmFtb2NybS5ydSJ9.Ahovm3FwldiY4BBd8mLL9OHPzhVX3TIy8JFZ-5SNruaZjtydckVTHEdYF_Fyp0gE_lD_JFN_8DG-OTZB0jHuVfZ8Eb3z2jCCr9WuziqbFyKKcJIJhlgBL5paEYzRFNSMENfnggUX-3_RgpqPuNZ45xTyr1yKplh64D8zIr_dqYKAoJxE88geQ-NUAKgZWa_o2P5JXYw4T8e-jNv9smbLK7y0TSpcSpKJbT5SwUwJYrcZpo7JXNQnLYEIES_77j_A4A9YIutrQoAp-6LQFSRHs1m8yVkWPKPYVke2zFTUd7T-qxOVtWTy3aCCnt0ABZXxmbi1A_TafJ6BCoKNjXi-yg'); // Долгоживущий токен
define('AS_LOGIN', 'kraftcompany@mail.ru');
define('AS_PASSWORD', 'UMkZLyOI'); // Для Basic Auth от АС

$apiClient = new AmoCRMApiClient();
$longLivedAccessToken = new LongLivedAccessToken(ACCESS_TOKEN);

try {
    $apiClient->setAccessToken($longLivedAccessToken)
        ->setAccountBaseDomain(CRM_DOMAIN);
    logMessage("Webhook initialized successfully");
} catch (\Exception $e) {
    logMessage("API initialization error", $e->getMessage());
    exit;
}


// Проверка Basic Auth
$authUser = $_SERVER['PHP_AUTH_USER'] ?? null;
$authPass = $_SERVER['PHP_AUTH_PW'] ?? null;

if (!$authUser && isset($_SERVER['HTTP_AUTHORIZATION'])) {
    if (preg_match('/Basic\s+(.*)$/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
        list($authUser, $authPass) = explode(':', base64_decode($m[1]), 2) + [null, null];
    }

}
if (!hash_equals(AS_LOGIN, (string) $authUser) || !hash_equals(AS_PASSWORD, (string) $authPass)) {
    header('HTTP/1.1 401 Unauthorized');
    logMessage("Unauthorized MTS");
    echo 'Unauthorized';
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

// Чтобы платформа не считала отправку ошибкой — отправляем 200 сразу
header('Content-Type: application/json');
http_response_code(200);
echo json_encode(['status' => 'ok']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($input['EventType']) && $input['EventType'] == 26) {

    // Инициализация API клиента
    $apiClient = new AmoCRMApiClient();
    $longLivedAccessToken = new LongLivedAccessToken(ACCESS_TOKEN);

    try {
        $apiClient->setAccessToken($longLivedAccessToken)
            ->setAccountBaseDomain(CRM_DOMAIN);
        logMessage("Webhook initialized successfully");
    } catch (\Exception $e) {
        logMessage("API initialization error", $e->getMessage());
        exit;
    }

    $callId = $input['CallID'];
    $an = $input['AN']; // Номер звонящего для поиска контакта
    $recDur = $input['Recdur'] ?? 0; // Длительность записи
    $recordingUrl = $input['Generic'] ?? null; // Предполагаемая ссылка на запись

    //формотирование номера
    $digits = preg_replace('/\D+/', '', $an);
    if (strlen($digits) === 10) {
        $digits = '7' . $digits;
    }

    try {
        // Поиск или создание контакта по номеру
        $filterContact = new ContactsFilter();
        $filterContact->setQuery($digits);
        $contacts = $apiClient->contacts();
        $contactsCollection = $contacts->get($filterContact);
        $contactModel = null;
        foreach ($contactsCollection as $c) {
            $contactModel = $c;
            break;
        }
        if (empty($contactModel)) {
            logMessage('Not foind client');
            exit;
        } else {
            $contactId = $contactModel->getId();
            logMessage('Foind client', $contactId);
        }
    } catch (\Exception $e) {
        logMessage("API initialization error", $e->getMessage());
        exit;
    }

    try {
        // Поиск сделки
        $leads = $apiClient->leads();
        $filterLead = new LeadsFilter();
        $filterLead->setResponsibleUserId($contactId);
        $leadsCollection = $this->apiClient->leads()->get($filter);
        $leadModel = null;
        foreach ($leadsCollection as $c) {
            $leadModel = $c;
            break;
        }
        if (empty($leadModel)) {
            logMessage('Not foind lead');
            exit;
        }
    } catch (\Exception $e) {
        logMessage("API initialization error", $e->getMessage());
        exit;
    }
    // Прикрепление записи к сделке
    if ($recDur > 0 && $recordingUrl) {
       try {
            // Скачиваем запись разговора
            $ch = curl_init($recordingUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            $audioContent = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            
            if ($httpCode !== 200 || empty($audioContent)) {
                throw new Exception("Failed to download recording from URL: $recordingUrl");
            }
            
            // Сохраняем во временный файл
            $tempFile = tempnam(sys_get_temp_dir(), 'mts_call') . '.mp3';
            file_put_contents($tempFile, $audioContent);
            
            // Создаем примечание с вложением
            $notesService = $apiClient->notes('leads');
            $note = $notesService->create();
            
            $note->setEntityId($leadId)
                ->setEntityType('leads')
                ->setNoteType('attachment')
                ->setParams([
                    'file' => $tempFile,
                    'filename' => "call_{$callId}.mp3",
                    'comment' => "Запись разговора ({$recDur} сек.)"
                ]);
            
            $notesService->add($note);
            
            // Удаляем временный файл
            unlink($tempFile);
            
            logMessage("Recording attached to lead ID: {$leadId}");
            
        } catch (\Exception $e) {
            logMessage("Error attaching recording", $e->getMessage());
        }
}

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