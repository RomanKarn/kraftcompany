<?php
require_once __DIR__ . '/../vendor/autoload.php';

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

define('MTS_API_URL', 'https://aa.mts.ru/api/v5/records/getfile');
define('YOUR_API_KEY', '7BsWLzh6fhBGn7aKISgDmUlLOstMpGx0VlIEHc9IGWEz2SCNs6PTnmCVlsiyCgEzx3kopkRrSTb78905UW5aGD');
define('UNVERSAL_PHONE', '9128566970');

// Проверка Basic Auth
$authUser = $_SERVER['PHP_AUTH_USER'] ?? null;
$authPass = $_SERVER['PHP_AUTH_PW'] ?? null;

if (!$authUser && isset($_SERVER['HTTP_AUTHORIZATION'])) {
    if (preg_match('/Basic\s+(.*)$/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
        list($authUser, $authPass) = explode(':', base64_decode($m[1]), 2) + [null, null];
    }

}
if (!hash_equals(AS_LOGIN, (string)$authUser) || !hash_equals(AS_PASSWORD, (string)$authPass)) {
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
    $an = $input['AN'];
    $recDur = $input['Recdur'];

    //формотирование номера
    $digits = preg_replace('/\D+/', '', $an);
    if (strlen($digits) === 10) {
        $digits = '+7' . $digits;
    }

    // Поиск контакта по номеру
    try {
        try {
            $filterContact = new ContactsFilter();
            $filterContact->setQuery($digits);
            $contactsCollection = $apiClient->contacts()->get($filterContact);
        } catch (\Throwable $e) {
            // SDK может бросать исключение при 204 No Content — считаем это "ничего не найдено"
            $msg = $e->getMessage();
            if (stripos($msg, 'no content') !== false || stripos($msg, '204') !== false) {
                $contactsCollection = []; // пустой результат
                logMessage('Contacts search returned no content (treated as empty)', $digits);
            } else {
                // неожиданная ошибка — логируем и пробрасываем
                logMessage('Unexpected error when searching contacts', $msg);
                throw $e;
            }
        }

        $contactModel = null;
        if(!empty($contactsCollection)) {
            foreach ($contactsCollection as $c) {
                $contactModel = $c;
                break;
            }
        }

        if (empty($contactModel)) {
            logMessage('Not foind client');
            $contactId = createClientIsPhone($digits, CRM_DOMAIN, ACCESS_TOKEN);

        } else {
            $contactId = $contactModel->getId();
            logMessage('Foind client', $contactId);
        }
    } catch (\Exception $e) {
        logMessage("API initialization error", $e->getMessage());
        exit;
    }

    // Поиск сделки
    try {
        if (empty($contactId)) {
            throw new \RuntimeException('Empty contactId');
        }

        $leads = foindLead($contactId, CRM_DOMAIN, ACCESS_TOKEN);

        if (empty($leads)) {
            logMessage('No leads linked to contact', $contactId);
            $leadId = createLead($contactId, CRM_DOMAIN, ACCESS_TOKEN, $digits);
        }
        else
        {
            $leadId = (int)($leads[0]['id'] ?? 0);
        }

        if ($leadId <= 0) {
            logMessage('Invalid lead id in response', $leads[0] ?? $leads);
            throw new \RuntimeException('Empty $leadId');
            exit;
        }

        logMessage('Found linked lead', ['contactId' => $contactId, 'leadId' => $leadId]);
    } catch (\Throwable $e) {
        logMessage('Error fetching leads for contact', $e->getMessage());
        exit;
    }

    // Прикрепление записи к сделке
    if ($recDur > 0) {
        try {
            // Сохраняем задачу в очередь для асинхронной обработки
            $queueFile = __DIR__ . '/../cron/recording_queue.json';
            $queue = file_exists($queueFile) ? json_decode(file_get_contents($queueFile), true) : [];

            $task = [
                'callId' => $callId,
                'leadId' => $leadId,
                'universalPhone' => UNVERSAL_PHONE,
                'recDur' => $recDur,
                'eventTime' => $input['EventTime'] ?? date('Y-m-d H:i:s'),
                'createdAt' => time()
            ];

            $queue[] = $task;
            file_put_contents($queueFile, json_encode($queue, JSON_UNESCAPED_UNICODE));

            logMessage('Recording task queued', $task);
        } catch (\Exception $e) {
            logMessage("Error queuing recording task", $e->getMessage());
        }

    }
}

function createClientIsPhone($phone, $crmDomain, $accessToken) : int
{
    $newContactPayload = [
        [
            'first_name' => "Авто создание контакта из звонка {$phone}",
            'custom_fields_values' => [
                [
                    'field_id' => 208373,
                    'field_code' => 'PHONE',
                    'values' => [
                        ['value' => $phone, 'enum_id' => 233397, 'enum_code' => 'WORK']
                    ]
                ]
            ]
        ]
    ];

    $url = "https://{$crmDomain}/api/v4/contacts";

    $chCreate = curl_init($url);
    curl_setopt($chCreate, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($chCreate, CURLOPT_POST, true);
    curl_setopt($chCreate, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $accessToken,
        'Content-Type: application/json',
        'Accept: application/json'
    ]);
    curl_setopt($chCreate, CURLOPT_POSTFIELDS, json_encode($newContactPayload));
    curl_setopt($chCreate, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($chCreate, CURLOPT_TIMEOUT, 30);

    $createResp = curl_exec($chCreate);
    $createHttpCode = curl_getinfo($chCreate, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($chCreate);
    curl_close($chCreate);

    if ($createResp === false || $curlErr) {
        logMessage('cURL error while creating contact: ' . $curlErr);
        exit;
    }
    if ($createHttpCode < 200 || $createHttpCode >= 300) {
        logMessage("Failed to create contact. HTTP code: {$createHttpCode}", $createResp);
        exit;
    }

    $created = json_decode($createResp, true);
    $createdItem = $created['_embedded']['contacts'] ?? null;

    if (is_array($createdItem) && !empty($createdItem[0]['id'])) {
        $contactId = (int)$createdItem[0]['id'];
        logMessage('Contact created', ['contactId' => $contactId, 'payload' => $createdItem]);
        return $contactId;
    } else {
        logMessage('Contact created but cannot extract id', $created);
        exit;
    }
}

function foindLead($contactId, $crmDomain, $accessToken)
{
    $url = "https://{$crmDomain}/api/v4/contacts/{$contactId}?with=leads";

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $accessToken,
        'Accept: application/json',
    ]);

    $respBody = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($respBody === false || $curlErr) {
        logMessage('cURL error while requesting contact leads: ' . $curlErr);
        exit;
    }

    if ($httpCode !== 200) {
        logMessage("Failed to fetch contact with leads. HTTP code: {$httpCode}", $respBody);
        exit;
    }

    $data = json_decode($respBody, true);
    if (!is_array($data)) {
        logMessage('Invalid JSON in contact leads response', $respBody);
        exit;
    }

    $leads = $data['_embedded']['leads'] ?? [];

    return $leads;
}

function createLead($contactId, $crmDomain, $accessToken, $phone = null) : int
{

    $leadName = "Авто создание сделки из звонка {$phone} / {$contactId}"; // название сделки — можно изменить
    $createPayload = [
        [
            'name' => $leadName,
            '_embedded' => [
                'contacts' => [
                    [
                        'id' => $contactId,
                    ]
                ]
            ]
        ]
    ];
    // ваша константа
    $url = "https://{$crmDomain}/api/v4/leads";

    $chCreate = curl_init($url);
    curl_setopt($chCreate, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($chCreate, CURLOPT_POST, true);
    curl_setopt($chCreate, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $accessToken,
        'Content-Type: application/json',
        'Accept: application/json'
    ]);
    curl_setopt($chCreate, CURLOPT_POSTFIELDS, json_encode($createPayload));
    curl_setopt($chCreate, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($chCreate, CURLOPT_TIMEOUT, 30);

    $createResp = curl_exec($chCreate);
    $createHttpCode = curl_getinfo($chCreate, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($chCreate);
    curl_close($chCreate);

    if ($createResp === false || $curlErr) {
        logMessage('cURL error while creating lead: ' . $curlErr);
        exit;
    }

    if ($createHttpCode < 200 || $createHttpCode >= 300) {
        logMessage("Failed to create lead. HTTP code: {$createHttpCode}", $createResp);
        exit;
    }

    $created = json_decode($createResp, true);
    // API обычно возвращает массив созданных сущностей
    $createdItem = $created[0] ?? ($created['_embedded']['leads'][0] ?? null);

    if (is_array($createdItem) && !empty($createdItem['id'])) {
        $leadId = (int)$createdItem['id'];
        logMessage('Lead created', ['leadId' => $leadId, 'payload' => $createdItem]);
        return $leadId;
    } else {
        logMessage('Lead created but cannot extract id', $created);
        exit;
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