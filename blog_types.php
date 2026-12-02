<?php
declare(strict_types=1);

const BLOG_BRANDS = [
    'toppersexam' => ['name' => 'Toppersexam', 'mark' => 'T', 'category' => 'Govt jobs · Exams', 'url' => 'https://toppersexam.com/'],
    'naturalayush' => ['name' => 'NaturalAyush', 'mark' => 'N', 'category' => 'Ayurveda · Wellness', 'url' => 'https://naturalayush.com/'],
    'softcomcomputer' => ['name' => 'SoftcomComputer', 'mark' => 'S', 'category' => 'Tech · Software', 'url' => 'https://softcomcomputer.com/'],
];

const BLOG_TYPES = [
    'auto' => 'Auto — detect from topic',
    'recruitment' => 'Recruitment / Vacancy Notification',
    'admit_card' => 'Admit Card / Hall Ticket',
    'result' => 'Result / Merit List',
    'syllabus' => 'Syllabus & Exam Pattern',
    'answer_key' => 'Answer Key & Objection',
    'cut_off' => 'Cut Off Marks',
    'preparation' => 'Preparation Strategy / Study Plan',
    'previous_papers' => 'Previous Year Papers',
    'current_affairs' => 'Current Affairs / GK',
];

function blog_brand(string $key = 'toppersexam'): array {
    $brand = BLOG_BRANDS[$key] ?? BLOG_BRANDS['toppersexam'];
    return $brand + ['domain' => (string)parse_url($brand['url'], PHP_URL_HOST)];
}

function is_recruitment_blog(string $title, ?array $brief = null, array $options = []): bool {
    if (($brief['brand'] ?? 'toppersexam') !== 'toppersexam') return false;
    $types = $options['editorial']['types'] ?? $brief['types'] ?? ['auto'];
    if ($types !== ['auto']) return in_array('recruitment', $types, true);
    return !preg_match('/\b(?:admit card|hall ticket|answer key|merit list|cut[ -]?off|previous year papers?|results?|mock tests?|test series|mcqs|printed edition|study plan)\b/i', $title)
        && preg_match('/\b(?:recruitment|vacanc(?:y|ies)|hiring)\b|भर्ती|रिक्ति/iu', $title) === 1;
}

function direct_blog_brief(array $input): array {
    $site = $input['brand'] ?? null;
    $rawTypes = $input['types'] ?? (isset($input['type']) ? [$input['type']] : ['auto']);
    $remark = is_string($input['remark'] ?? null) ? trim($input['remark']) : '';
    $topic = is_string($input['topic'] ?? null) ? trim($input['topic']) : '';
    if (!is_array($rawTypes) || array_filter($rawTypes, 'is_string') !== $rawTypes
        || array_diff($rawTypes, array_keys(BLOG_TYPES))) {
        throw new InvalidArgumentException('Choose only blog types from the list.');
    }
    $types = array_values(array_unique($rawTypes));
    if (count($types) > 1) $types = array_values(array_diff($types, ['auto']));
    if (!$types) $types = ['auto'];
    if (!is_string($site) || !isset(BLOG_BRANDS[$site])
        || ($site !== 'toppersexam' && $types !== ['auto']) || $topic === ''
        || mb_strlen($remark) > 2000
        || str_contains($topic, "\n") || str_contains($topic, "\r")) {
        throw new InvalidArgumentException('Choose a brand, select valid blog types, and enter one topic per line.');
    }
    return ['brand' => $site, 'type' => $types[0], 'types' => $types, 'topic' => $topic, 'remark' => $remark];
}
