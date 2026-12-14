<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\LearningGap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Root-gap finder: when a student cannot do a question, walk down through the ideas
 * it depends on (often taught in earlier grades) until one is solid, remember the
 * deepest weak one, and bring it back for review later.
 *
 * Uses helpers from PhotoHelp. Correct answers never leave the server before the
 * student has chosen.
 */
trait RootFinder
{
    // POST /api/ai/textbook/learn/root  {session_id}
    public function rootStart(Request $request): JsonResponse
    {
        set_time_limit(180);
        $request->validate(['session_id' => 'required|uuid']);

        $photo = Cache::get('photohelp:' . $request->input('session_id'));
        if (!is_array($photo) || $photo['user'] !== $request->user()->id) {
            return $this->photoError('am', 'expired');
        }

        $grade = $photo['grade'];
        $data = $this->askJson(
            "A Grade {$grade} {$photo['subject']} student in Ethiopia cannot solve this question:\n{$photo['question']}\n\n"
            . "List the earlier ideas this question depends on, from the closest to the most basic, at most 3. "
            . "Use the Ethiopian curriculum; each grade must be {$grade} or lower. For each idea write one short "
            . "multiple choice check question (not the student's question) with exactly 4 options, and a 2 to 3 sentence explanation. "
            . ($photo['language'] === 'am' ? 'Write question, options and explanation in Amharic. ' : '')
            . "Write topic and keywords in the language of the textbook (English except for the Amharic subject). "
            . 'Reply with JSON only: {"chain":[{"grade":8,"topic":"","keywords":"","question":"","options":["","","",""],"answer":0,"explanation":""}]}',
            $photo['language']
        );

        $chain = [];
        foreach (array_slice((array) ($data['chain'] ?? []), 0, 3) as $item) {
            $check = $this->cleanCheck($item);
            $level = (int) ($item['grade'] ?? 0);
            $topicRaw = $item['topic'] ?? '';
            $topic = trim(is_array($topicRaw) ? implode(' ', array_map('strval', $topicRaw)) : (string) $topicRaw);
            if ($check === null || $topic === '' || $level < 1 || $level > $grade) continue;

            $keywordsRaw = $item['keywords'] ?? '';
            $keywords = trim(is_array($keywordsRaw) ? implode(' ', array_map('strval', $keywordsRaw)) : (string) $keywordsRaw);

            $chain[] = $check + [
                'grade'    => $level,
                'topic'    => mb_substr($topic, 0, 190),
                'keywords' => $keywords !== '' ? $keywords : $topic,
            ];
        }
        if (empty($chain)) {
            return $this->photoError($photo['language'], 'ai');
        }

        $id = (string) Str::uuid();
        $state = [
            'user'     => $photo['user'],
            'language' => $photo['language'],
            'subject'  => $photo['subject'],
            'grade'    => $grade,
            'topic'    => mb_substr($photo['topic'], 0, 190),
            'keywords' => $photo['keywords'],
            'chain'    => $chain,
            'at'       => 0,
            'weakest'  => null,
        ];
        Cache::put('root:' . $id, $state, $this->photoTtl);

        return $this->checkResponse($id, $state);
    }

    // POST /api/ai/textbook/learn/root/answer  {root_id, choice}
    public function rootAnswer(Request $request): JsonResponse
    {
        $request->validate(['root_id' => 'required|uuid', 'choice' => 'required|integer|between:0,3']);

        $id = $request->input('root_id');
        $state = Cache::get('root:' . $id);
        if (!is_array($state) || $state['user'] !== $request->user()->id) {
            return $this->photoError('am', 'expired');
        }

        $correct = (int) $request->input('choice') === $state['chain'][$state['at']]['answer'];
        if (!$correct) {
            $state['weakest'] = $state['at'];
            if ($state['at'] + 1 < count($state['chain'])) {
                $state['at']++;
                Cache::put('root:' . $id, $state, $this->photoTtl);

                return $this->checkResponse($id, $state, false);
            }
        }

        // Finished. If every check below was fine, the gap is the question's own topic.
        $root = $state['weakest'] === null ? null : $state['chain'][$state['weakest']];
        $level = $root['grade'] ?? $state['grade'];
        $topic = $root['topic'] ?? $state['topic'];
        [$book, $page] = $this->findBookPage($state['subject'], $level, $topic, $root['keywords'] ?? $state['keywords']);

        $gap = LearningGap::firstOrNew([
            'user_id' => $state['user'], 'subject' => $book, 'grade' => $level, 'topic' => $topic,
        ]);
        $gap->page_number = $page ?? $gap->page_number;
        $gap->stage = 0;
        $gap->due_at = null;
        $gap->save();
        Cache::forget('root:' . $id);

        return response()->json([
            'success'     => true,
            'done'        => true,
            'correct'     => $correct,
            'found_below' => $root !== null,
            'explanation' => $root['explanation'] ?? '',
            'gap'         => $this->gapData($gap),
        ]);
    }

    // GET /api/ai/textbook/learn/gaps
    public function gaps(Request $request): JsonResponse
    {
        $gaps = LearningGap::where('user_id', $request->user()->id)->orderByDesc('grade')->orderBy('id')->get();

        return response()->json(['success' => true, 'gaps' => $gaps->map(fn ($g) => $this->gapData($g))->all()]);
    }

    // POST /api/ai/textbook/learn/gaps/{gap}/review
    public function gapReview(Request $request, int $gap): JsonResponse
    {
        set_time_limit(180);
        $row = LearningGap::where('user_id', $request->user()->id)->findOrFail($gap);
        if (in_array($row->status(), ['waiting', 'mastered'], true)) {
            return response()->json(['success' => false, 'message' => 'የክለሳ ጊዜው ገና ነው።'], 409);
        }

        $check = $this->cleanCheck($this->askJson(
            "Write one new multiple choice question that checks whether a Grade {$row->grade} {$row->subject} student "
            . "in Ethiopia understands: {$row->topic}. Exactly 4 options and a 2 sentence explanation, all in Amharic "
            . '(keep technical terms in English). Reply with JSON only: {"question":"","options":["","","",""],"answer":0,"explanation":""}',
            'am'
        ));
        if ($check === null) {
            return $this->photoError('am', 'ai');
        }
        Cache::put("review:{$row->id}", $check, $this->photoTtl);

        return response()->json(['success' => true, 'question' => $check['question'], 'options' => $check['options']]);
    }

    // POST /api/ai/textbook/learn/gaps/{gap}/answer  {choice}
    public function gapAnswer(Request $request, int $gap): JsonResponse
    {
        $request->validate(['choice' => 'required|integer|between:0,3']);
        $row = LearningGap::where('user_id', $request->user()->id)->findOrFail($gap);

        $check = Cache::pull("review:{$row->id}"); // each question can be answered once
        if (!is_array($check)) {
            return $this->photoError('am', 'expired');
        }
        $correct = (int) $request->input('choice') === $check['answer'];
        $row->recordAnswer($correct);

        return response()->json([
            'success'     => true,
            'correct'     => $correct,
            'answer'      => $check['answer'],
            'explanation' => $check['explanation'],
            'gap'         => $this->gapData($row),
        ]);
    }

    private function checkResponse(string $id, array $state, ?bool $previousCorrect = null): JsonResponse
    {
        $check = $state['chain'][$state['at']];

        return response()->json([
            'success'  => true,
            'done'     => false,
            'correct'  => $previousCorrect,
            'root_id'  => $id,
            'grade'    => $check['grade'],
            'topic'    => $check['topic'],
            'question' => $check['question'],
            'options'  => $check['options'],
        ]);
    }

    /** Validate an AI-written question and shuffle it (models tend to put the answer first). */
    private function cleanCheck(mixed $item): ?array
    {
        $question = trim((string) ($item['question'] ?? ''));
        $options = array_values((array) ($item['options'] ?? []));
        $answer = $item['answer'] ?? null;
        if ($question === '' || count($options) !== 4 || !is_numeric($answer) || !isset($options[(int) $answer])) {
            return null;
        }
        $options = array_map(fn ($o) => trim((string) $o), $options);
        if (count(array_unique($options)) !== 4 || in_array('', $options, true)) {
            return null;
        }
        $right = $options[(int) $answer];
        shuffle($options);

        return [
            'question'    => $question,
            'options'     => $options,
            'answer'      => array_search($right, $options, true),
            'explanation' => trim((string) ($item['explanation'] ?? '')),
        ];
    }

    private function askJson(string $prompt, string $language): ?array
    {
        for ($try = 0; $try < 2; $try++) {
            $result = $this->aiRouter->ask($prompt, ['language' => $language, 'skip_ollama' => true, 'first_timeout' => 15]);
            if (empty($result['success'])) return null;

            $text = (string) preg_replace($this->strayLetters(), '', (string) $result['response']);
            $data = preg_match('/\{.*\}/s', $text, $m) ? json_decode($m[0], true) : null;
            if (is_array($data)) return $data;
        }

        return null;
    }

    /** [book subject, page in the PDF or null]. Grades 1-8 teach the sciences in one book. */
    private function findBookPage(string $subject, int $grade, string $topic, string $keywords): array
    {
        $book = $grade <= 8 && in_array($subject, ['Biology', 'Chemistry', 'Physics'], true) ? 'General Science' : $subject;

        foreach ([[$topic, 'phrase'], [$topic, 'and'], [$keywords, 'and']] as [$term, $mode]) {
            $found = $this->searchTextbook($term, [$grade], [$book], 'new_topic', '', $mode);
            if (!empty($found)) return [$book, (int) $found[0]['page_number']];
        }

        return [$book, null];
    }

    private function gapData(LearningGap $gap): array
    {
        $page = $gap->page_number;

        return [
            'id'           => $gap->id,
            'subject'      => $gap->subject,
            'grade'        => $gap->grade,
            'topic'        => $gap->topic,
            'status'       => $gap->status(),
            'due_at'       => $gap->due_at?->toIso8601String(),
            'printed_page' => $page ? $this->printedByOffset($gap->grade, $gap->subject, $page) : null,
            'image_url'    => $page
                ? url('/api/ai/textbook/page-image/' . $gap->grade . '/' . rawurlencode($gap->subject) . '/' . $page)
                : null,
        ];
    }
}
