<?php

namespace App\Http\Controllers;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use App\Models\CBT;
use App\Models\Questions;
use App\Models\QuestionOptions;
use App\Models\Client;
use App\Models\Admissions;
use App\Models\ExamQuestions;
use App\Models\Payments;
use App\Models\ExamRetake;
use DB;
use App\Models\ExamResult;
use App\Models\ExamResultMaster;
use App\Models\ExamSession;
use Carbon\Carbon;

use Maatwebsite\Excel\Facades\Excel;
use App\Imports\QuestionsImport;

use Illuminate\Validation\ValidationException;

class CBTController extends Controller
{
    public function RetrieveAll()
    {
        $cbt = CBT::with('course', 'cohort')
        ->orderBy('created_at', 'desc')
        ->get();
        return response()->json($cbt);
    }


    public function retakeExam(Request $request){
        {
            // $request->validate([
            //     'examId' => 'required|integer|exists:cbts,id',
            //     'clientId' => 'required|integer|exists:clients,id',
            // ]);

            $examId = $request->examId;
            $clientId = $request->clientId;

            // Check if the client has already retaken this exam
            $examRetake = ExamRetake::where('examId', $examId)
                                    ->where('clientId', $clientId)
                                    ->first();

            if ($examRetake) {
                // Increment retake_count if the record exists
                $examRetake->increment('retake_count');
            } else {
                // Create a new record with retake_count = 1
                ExamRetake::create([
                    'examId' => $examId,
                    'clientId' => $clientId,
                    'retake_count' => 1,
                    'permittedBy' => Auth::id(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Exam retake request processed successfully',
            ]);
        }
    }
    // public function RetrieveClientWithCohort($client_id)
    // {
    //     $now = Carbon::now(); // Get the current timestamp
    //     $midnight = Carbon::today()->endOfDay();
    //     $cbts = CBT::with('course', 'cohort', 'clientCohort')
    //         ->where('status', 'active')
    //         ->whereDate('examDate', Carbon::today()->toDateString()) // Ensure exam is today
    //         ->whereTime('examTime', '>=', $now->toTimeString()) // Ensure exam time is now or later
    //         ->whereTime('examTime', '<=', $midnight->toTimeString())
    //         ->whereHas('clientCohort', function ($query) use ($client_id) {
    //             $query->where('status', '=', 'ADMITTED')
    //                   ->where('client_id', $client_id);
    //         })
    //         ->where(function ($query) use ($client_id) {
    //             $query->whereDoesntHave('cbt_exam_result', function ($subQuery) use ($client_id) {
    //                 $subQuery->where('clientId', $client_id);
    //             })
    //             ->orWhere('canRetake', 1); // Allow if retakes are allowed
    //         })
    //         ->get();

    //     return response()->json($cbts);
    // }

  public function retrieveClientWithCohort($clientId)
{
    $now = Carbon::now();

    // $exams = CBT::join('admissions', 'admissions.cohort_id', '=', 'cbt_exams.cohortId')
    //     ->join('course_list', 'course_list.course_id', '=', 'cbt_exams.courseId')
    //     ->where('admissions.client_id', $clientId)
    //     ->where('admissions.status', 'ADMITTED')
    //     ->where('cbt_exams.status', 'active')
    //     ->orderBy('cbt_exams.created_at', 'desc')
    //     ->select([
    //         'cbt_exams.*',
    //         'course_list.course_id',
    //         'course_list.course_name',
    //     ])
    //     ->get();


    $exams = CBT::join('admissions', 'admissions.cohort_id', '=', 'cbt_exams.cohortId')
    ->join('course_list', 'course_list.course_id', '=', 'cbt_exams.courseId')
    ->where('admissions.client_id', $clientId)
    ->where('admissions.status', 'ADMITTED')
    ->whereNull('admissions.deleted_at')
    ->where('cbt_exams.status', 'active')
    // Only exams for a course this admission actually registered for
    ->whereExists(function ($q) {
        $q->select(DB::raw(1))
          ->from('payments')
          ->whereColumn('payments.admission_number', 'admissions.admission_number')
          ->whereColumn('payments.course_id', 'cbt_exams.courseId');
    })
    ->orderBy('cbt_exams.created_at', 'desc')
    ->select([
        'cbt_exams.*',
        'course_list.course_id',
        'course_list.course_name',
    ])
    ->distinct()
    ->get();

    $courseIds = $exams->pluck('course_id')->unique()->values();
    $examIds = $exams->pluck('examId')->unique()->values();

    $payments = Payments::where('client_id', $clientId)
        ->whereIn('course_id', $courseIds)
        ->get()
        ->keyBy('course_id');

    $attempts = ExamResultMaster::where('clientId', $clientId)
        ->whereIn('examId', $examIds)
        ->selectRaw('examId, COUNT(*) as attempt_count')
        ->groupBy('examId')
        ->get()
        ->keyBy('examId');

    $retakes = ExamRetake::where('clientId', $clientId)
        ->whereIn('examId', $examIds)
        ->get()
        ->keyBy('examId');

    $eligibleForAnyExam = false;

    $exams = $exams->map(function ($exam) use (
        $payments,
        $attempts,
        $retakes,
        $now,
        &$eligibleForAnyExam
    ) {
        $payment = $payments->get($exam->course_id);
        $attemptCount = (int) optional($attempts->get($exam->examId))->attempt_count;
        $retakeCount = (int) optional($retakes->get($exam->examId))->retake_count;

        $examDateTime = Carbon::parse($exam->examDate . ' ' . $exam->examTime);

        if (!$payment || $payment->part_payment < $payment->amount) {
            $exam->status2 = 'incomplete payment';
        } elseif ($now->lt($examDateTime)) {
            $exam->status2 = 'not yet available';
        } else {
            $allowedAttempts = 1 + $retakeCount;

            if ($attemptCount >= $allowedAttempts) {
                $exam->status2 = 'cannot retake exam';
            } else {
                $exam->status2 = 'eligible for exam';
                $eligibleForAnyExam = true;
            }
        }

        return $exam;
    });

    return response()->json([
        'client_status' => $eligibleForAnyExam ? 'eligible for exam' : 'not eligible',
        'exams' => $exams->values(),
    ]);
}


// public function RetrieveClientWithCohort($client_id)
// {
//     $now = Carbon::now();
//     $midnight = Carbon::today()->endOfDay();

//     // Fetch all exams for the client
//     $cbts = CBT::with('course', 'cohort', 'clientCohort')
//         ->where('status', 'active')
//         ->whereDate('examDate', Carbon::today()->toDateString()) // Ensure exam is today
//         ->whereTime('examTime', '<=', $midnight->toTimeString())
//         ->whereHas('clientCohort', function ($query) use ($client_id) {
//             $query->where('status', '=', 'ADMITTED')
//                   ->where('client_id', $client_id);
//         })
//         ->orderBy('created_at', 'desc')
//         ->get();

//     $client_status = 'not eligible'; // Default status
//     $eligible_for_exam = false; // Flag to check if any exam is available now

//     // Process each exam
//     $cbts = $cbts->map(function ($exam) use ($client_id, $now, &$eligible_for_exam, &$client_status) {
//         $course_id = $exam->course->course_id;

//         // Retrieve payment record for the course
//         $payment = Payments::where('client_id', $client_id)
//             ->where('course_id', $course_id)
//             ->first();

//         // Retrieve all past attempts of the exam
//         $examAttempts = ExamResultMaster::where('clientId', $client_id)
//             ->where('examId', $exam->id)
//             ->get();

//         // Retrieve total score from all exam questions
//         $totalScore = ExamQuestions::where('examId', $exam->id)
//             ->sum('score');

//         $canRetake = true; // Default retake status

//         // If the student has taken the exam before
//         if (!$examAttempts->isEmpty() && $totalScore > 0) {
//             foreach ($examAttempts as $attempt) {
//                 // Calculate percentage score for each attempt
//                 $percentageScore = ($attempt->score / $totalScore) * 100;

//                 // If any attempt has a score of 50% or higher, do not allow retake
//                 if ($percentageScore >= 50) {
//                     $canRetake = false;
//                     break;
//                 }
//             }
//         }

//         // Determine eligibility status
//         if (!$payment || $payment->part_payment < $payment->amount) {
//             $exam->status2 = 'incomplete payment';
//         } elseif ($now->lt(Carbon::parse($exam->examTime))) {
//             $exam->status2 = 'not yet available';
//         } elseif (!$canRetake) {
//             $exam->status2 = 'cannot retake exam (score >= 50%)';
//         } else {
//             $exam->status2 = 'eligible for exam';
//             $eligible_for_exam = true;
//         }

//         return $exam;
//     });

//     // If at least one exam is available now, update client status
//     if ($eligible_for_exam) {
//         $client_status = 'eligible for exam';
//     }

//     return response()->json([
//         'client_status' => $client_status,
//         'exams' => $cbts
//     ]);
// }





    public function RetrieveCBT(Request $request)
    {
        $cbt = CBT::with('course', 'cohort', 'clientCohort')
        ->where('cohortId', '=', $request->cohort_id)
        ->get();
        return response()->json($cbt);
    }

      public function store(Request $request)
    {
        $data = $request->all();
        $cbt = CBT::create($data);
        return response()->json($cbt, 201);
    }


    public function updateCBT(Request $request, $examId)
    {
        $cbt = CBT::find($examId);

        if (!$cbt) {
            return response()->json([
                'error' => 'Exam not found',
            ], 404); // HTTP status code 404: Not Found
        }

        // Get the data from the request
        $data = $request->all();
        $cbt->update($data);
        return response()->json([
            'message' => 'Exam updated successfully',
            'data' => $cbt,
        ], 200); // HTTP status code 200: OK
    }




    public function cloneCBT($examId)
    {
        // Find the original exam
        $originalExam = CBT::find($examId);
        if (!$originalExam) {
            return response()->json(['message' => 'Exam not found'], 404);
        }

        // Clone the exam
        $newExam = CBT::create([
            'examName' => $originalExam->examName . ' (Copy)',
            'isShuffle' => $originalExam->isShuffle,
            'isRandom' => $originalExam->isRandom,
            'canRetake' => $originalExam->canRetake,
            'canSeeResult' => $originalExam->canSeeResult,
            'status' => 'inactive',
            'timeAllowed' => $originalExam->timeAllowed,
            'addedBy' => Auth::id(),
        ]);

        // Clone the questions
        $originalQuestions = ExamQuestions::where('examId', $examId)->get();
        foreach ($originalQuestions as $question) {
            ExamQuestions::create([
                'examId' => $newExam->examId,
                'questionId' => $question->questionId,
                'score' => $question->score
            ]);
        }



        return response()->json(['message' => 'Exam cloned successfully', 'new_exam_id' => $newExam->examId], 201);
    }


    public function RetrieveAllQuestions()
    {
        $questions = Questions::with('options')->get();
        return response()->json($questions);
    }

    public function RetrieveExamQuestions($examId)
    {
        $questions = Questions::
        with('options')
        ->whereHas('questions', function ($query) use ($examId) {
            $query->where('examId', $examId);
        })
        ->get();
        return response()->json($questions);

        // $doctors = User::where('role', 2)
        //     ->whereHas('hospital_admins', function ($query) use ($hospitalId) { // Pass hospitalId into closure
        //         $query->where('hospitalId', $hospitalId);
        //     })
        //     ->get();
    }



    /**
     * Legacy endpoint. Kept for compatibility but no longer exposes which
     * option is correct. Students now use POST cbt-exams/{examId}/start.
     */
    public function loadQuestions($examId)
    {
        $cbtExam = CBT::find($examId);

        if (!$cbtExam) {
            return response()->json(['error' => 'Exam not found'], 404);
        }

        $questions = ExamQuestions::with([
                'exams:examId,examName,timeAllowed',
                'questions:questionId,question',
                'questions.options:optionId,questionId,optionDetail',
            ])
            ->where('examId', $examId)
            ->get();

        if ($cbtExam->isShuffle == 1) {
            $questions = $questions->shuffle();
        }

        if ($cbtExam->isRandom == 1) {
            $questions->each(function ($examQuestion) {
                $examQuestion->questions->each(function ($question) {
                    $question->setRelation('options', $question->options->shuffle()->values());
                });
            });
        }

        return response()->json($questions->values());
    }


public function storeQuestion(Request $request)
{
    DB::beginTransaction(); // Start the transaction

    try {
        $data = $request->all();

        // Create the question and save it to the questions table
        // Note: Ensure 'options' is excluded from $data if your Questions model isn't set up to handle it
        $questionData = $data;
        unset($questionData['options']); // Prevent passing nested array to question creation
        $question = Questions::create($questionData);

        // Create the exam_question record
        $exam_question = ExamQuestions::create([
            'examId' => $data['examId'], // Pass the correct examId
            'questionId' => $question->questionId,
            'score' => $data['score'], // Ensure 'score' is passed
        ]);

        // Add options to the question
        // Fixed: Access 'optionDetail' from each option object (it's an array of assoc arrays)
        foreach ($data['options'] as $option) {
            QuestionOptions::create([
                'questionId' => $question->questionId, // Ensure this matches your table schema
                'optionDetail' => $option['optionDetail'], // Extract the string value
                'isCorrect' => $option['isCorrect'] ?? 0, // Use the sent value (string "0"/"1", Eloquent will cast)
            ]);
        }

        // If everything is successful, commit the transaction
        DB::commit();

        return response()->json($question, 201); // Return success response
    } catch (\Exception $e) {
        // If there is any exception, rollback the transaction
        DB::rollBack();

        // Log the error for debugging purposes (optional)
        \Log::error('Error storing question: ' . $e->getMessage());

        // Return error response
        return response()->json(['error' => 'Failed to store question.'], 500);
    }
}


    public function updateQuestion(Request $request, $questionId)
{
    $data = $request->all();

    // Find the question by ID
    $question = Questions::find($questionId);

    // Update the question details
    $question->update([
        'question' => $data['question'],
        'score' => $data['score']
    ]);

    // Collect all existing option IDs from the database for this question
    $existingOptionIds = QuestionOptions::where('questionId', $questionId)->pluck('optionId')->toArray();

    // Iterate over provided options to update or create as needed
    $receivedOptionIds = [];
    foreach ($data['options'] as $option) {
    if (isset($option['optionId']) && in_array($option['optionId'], $existingOptionIds)) {
        $existingOption = QuestionOptions::findOrFail($option['optionId']);
        $existingOption->update([
            'optionDetail' => $option['optionDetail'],
            'isCorrect' => isset($option['isCorrect']) && $option['isCorrect'] == "1" ? 1 : 0,
        ]);
        $receivedOptionIds[] = $option['optionId'];
    } else {
        $newOption = QuestionOptions::create([
            'questionId' => $question->questionId,
            'optionDetail' => $option['optionDetail'],
            'isCorrect' => isset($option['isCorrect']) && $option['isCorrect'] == "1" ? 1 : 0,
        ]);
        $receivedOptionIds[] = $newOption->optionId;
    }
}


    // Delete options that are not in the received options list
    QuestionOptions::where('questionId', $questionId)
        ->whereNotIn('optionId', $receivedOptionIds)
        ->delete();

    // Return the updated question with its options
    return response()->json($question->load('options'), 200);
}


public function deleteQuestion(Request $request, $questionId)
{
    try {
        $examId = $request->query('examId');

        if ($examId) {
            // Safe path: only remove from this exam; keep data other exams/results rely on.
            $result = DB::transaction(fn () => $this->removeQuestionsFromExam((int) $examId, [(int) $questionId]));

            if ($result['removed'] === 0) {
                return response()->json(['message' => 'Question not found in this exam.'], 404);
            }

            return response()->json(['message' => 'Question deleted successfully.'], 200);
        }

        DB::transaction(function () use ($questionId) {
            QuestionOptions::where('questionId', $questionId)->delete();
            Questions::where('questionId', $questionId)->delete();
        });

        return response()->json(['message' => 'Question and its options deleted successfully.'], 200);
    } catch (\Exception $e) {
        return response()->json(['error' => 'Failed to delete question.'], 500);
    }
}




public function submitExam(Request $request)
{
    $request->validate([
        'examId' => ['required', 'integer'],
        'answers' => ['present', 'array'],
        'answers.*.questionId' => ['required', 'integer'],
        'answers.*.optionSelected' => ['nullable', 'integer'],
    ]);

    $clientId = optional($request->user())->client_id;
    if (!$clientId) {
        return response()->json(['message' => 'Only registered students can submit exams.'], 403);
    }

    $exam = CBT::find((int) $request->input('examId'));
    if (!$exam) {
        return response()->json(['message' => 'Exam not found.'], 404);
    }

    // questionId => optionId|null (last answer wins if duplicated)
    $submitted = collect($request->input('answers', []))
        ->mapWithKeys(fn ($a) => [(int) $a['questionId'] => isset($a['optionSelected']) ? (int) $a['optionSelected'] : null]);

    return DB::transaction(function () use ($exam, $clientId, $submitted) {
        // Lock the open attempt so a double-click / network retry can't grade twice.
        $session = ExamSession::where('examId', $exam->examId)
            ->where('clientId', $clientId)
            ->whereNull('submittedAt')
            ->orderBy('sessionId')
            ->lockForUpdate()
            ->first();

        if (!$session) {
            $last = ExamSession::where('examId', $exam->examId)
                ->where('clientId', $clientId)
                ->whereNotNull('submittedAt')
                ->orderByDesc('submittedAt')
                ->first();

            if ($last && $last->masterId && $last->submittedAt->gt(now()->subMinutes(30))) {
                $master = ExamResultMaster::find($last->masterId);
                if ($master) {
                    return response()->json($this->submitResponse($exam, $master, true));
                }
            }

            // Attempt started before sessions existed: still enforce the rules.
            if ($reason = $this->examEligibilityError($clientId, $exam, Carbon::now())) {
                return response()->json(['message' => $reason], 403);
            }
        } elseif ($session->endsAt && now()->gt($session->endsAt->copy()->addMinutes(5))) {
            \Log::info("CBT late submit: exam {$exam->examId}, client {$clientId}, ended {$session->endsAt}");
        }

        $examQuestions = ExamQuestions::where('examId', $exam->examId)
            ->pluck('score', 'questionId');

        if ($examQuestions->isEmpty()) {
            return response()->json(['message' => 'This exam has no questions.'], 422);
        }

        $questionIds = $examQuestions->keys();
        $questionScores = Questions::whereIn('questionId', $questionIds)->pluck('score', 'questionId');
        $options = QuestionOptions::whereIn('questionId', $questionIds)
            ->get(['optionId', 'questionId', 'isCorrect'])
            ->groupBy('questionId');

        $attemptNumber = ExamResultMaster::where('examId', $exam->examId)
            ->where('clientId', $clientId)
            ->count() + 1;

        $master = ExamResultMaster::create([
            'examId' => $exam->examId,
            'clientId' => $clientId,
            'total_score' => 0,
        ]);

        $now = now();
        $rows = [];
        $total = 0;

        // Grade every question in the exam; unanswered ones are stored with no option.
        foreach ($questionIds as $questionId) {
            $questionOptions = $options->get($questionId, collect());
            $selectedId = $submitted->get((int) $questionId);
            $selected = $selectedId ? $questionOptions->firstWhere('optionId', $selectedId) : null;
            $isCorrect = $selected && (int) $selected->isCorrect === 1;

            $points = $questionScores[$questionId] ?? $examQuestions[$questionId] ?? 0;
            $earned = $isCorrect ? (float) $points : 0;
            $total += $earned;

            $rows[] = [
                'masterId' => $master->masterId,
                'clientId' => $clientId,
                'examId' => $exam->examId,
                'questionId' => $questionId,
                'optionSelected' => $selected ? $selected->optionId : null,
                'score' => $earned,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            ExamResult::insert($chunk);
        }

        $master->update(['total_score' => $total]);

        if ($session) {
            $session->update(['submittedAt' => $now, 'masterId' => $master->masterId]);
        } else {
            ExamSession::create([
                'examId' => $exam->examId,
                'clientId' => $clientId,
                'seed' => 1,
                'startedAt' => $now,
                'submittedAt' => $now,
                'masterId' => $master->masterId,
            ]);
        }

        return response()->json(array_merge(
            $this->submitResponse($exam, $master),
            ['attemptNumber' => $attemptNumber]
        ));
    });
}

// // Exam Results
// public function ExamResults()
// {
//     $results = ExamResult::with('clients')->get();
//     return response()->json($results);
// }
// public function ExamResults()
// {
//     $results = ExamResult::with('clients')->get();

//     // Add total score to each result
//     $results = $results->map(function ($result) use ($results) {
//         $result->total_score = $results->where('client_id', $result->client_id)->sum('score');
//         return $result;
//     });

//     return response()->json($results);
// }
public function ExamResults($examId)
{

    // $results = ExamResultMaster::join('cbt_exams', 'cbt_exams.examId', '=', 'cbt_master_results.examId')
    // ->join('clients', 'clients.client_id', '=', 'cbt_master_results.clientId')
    // ->join('cbt_exams_retake', 'cbt_exams_retake.examId', '=', 'cbt_master_results.examId')
    // ->where('cbt_master_results.examId', $examId)
    // ->select('cbt_master_results.*', 'cbt_exams.*', 'clients.*', 'cbt_exams_retake.*') // Explicitly select fields
    // ->get();

     $results = ExamResultMaster::with('exam', 'client')
    ->where('examId', $examId)
    ->get();
    return response()->json($results);
}


public function MyExamResult(Request $request)
{
    // Fetch the most recent exam result for the client in the specified exam
    // $result = ExamResult::join('clients', 'clients.client_id', '=', 'cbt_exams_results.clientId')
    //     ->join('cbt_exams', 'cbt_exams.examId', '=', 'cbt_exams_results.examId')
    //     ->where('cbt_exams_results.clientId', $request->client_id)
    //     ->where('cbt_exams_results.examId', $request->examId)
    //     ->orderBy('cbt_exams_results.created_at', 'desc')  // Sort by exam_date (assuming you have this column)
    //     ->select('cbt_exams.examName', 'clients.firstname', 'clients.surname', DB::raw('SUM(cbt_exams_results.score) as total_score'))
    //     ->groupBy('cbt_exams.examName', 'clients.client_id', 'clients.firstname', 'clients.surname', 'cbt_exams_results.created_at')
    //     ->first();
$result = ExamResultMaster::
        // join('cbt_exams', 'cbt_exams.examId', '=', 'cbt_master_results.examId')
        join('cbt_exams', 'cbt_exams.examId', '=', 'cbt_master_results.examId')
        ->join('clients', 'clients.client_id', '=', 'cbt_master_results.clientId')
        ->where('clientId', $request->client_id)
        ->where('cbt_master_results.examId', $request->examId)
        ->latest('cbt_master_results.created_at')->first();

    if ($result && (int) $result->canSeeResult === 0) {
        $result->total_score = null;
    }

    return response()->json($result);
}

public function myCBTExamResult($client_id)
{
    $results = ExamResultMaster::where('clientId', $client_id)
        ->with([
            'exam' => function ($query) {
                $query->select('examId', 'examName', 'examDate', 'examTime', 'canSeeResult');
            }
        ])
        ->select('masterId', 'clientId', 'total_score', 'examId')
        ->get()
        ->map(function ($result) {
            if ($result->exam && (int) $result->exam->canSeeResult === 0) {
                $result->total_score = null;
            }

            return $result;
        });

    return response()->json($results);
}


// See all results for an exam
public function CBTExamResults() {
    // $results = ExamResultMaster::with(['exam' => function ($query) {
    //         $query->select('examId', 'examName', 'examDate', 'canSeeResult'); // Include canSeeResult for validation
    //     }])
    //     ->select('masterId', 'clientId', 'total_score', 'examId') // Ensure examId is selected for relationship
    //     ->get();

    // // Modify results based on canSeeResult
    // $results->transform(function ($result) {
    //     if ($result->exam && $result->exam->canSeeResult == 0) {
    //         unset($result->total_score); // Remove total_score if canSeeResult is 0
    //     }
    //     return $result;
    // });
    $results = CBT::with('cohort')->orderBy('examDate', 'desc')->get();
    return response()->json($results);

}


// Delete Exam
public function deleteStudentExamResult($masterId){
    $examResultMaster = ExamResultMaster::find($masterId);
if ($examResultMaster) {
    $examResultMaster->examResults()->delete(); // Delete child records
    $examResultMaster->delete(); // Delete parent record
}

}


public function getUserExamResults($masterId)
{
    $result = ExamResultMaster::where('masterId', $masterId)
        ->with([
            'client',
            'exam',
            'exam_questions.questions.options',
            'cbt_results',
        ])
        ->first();

    if (!$result) {
        return response()->json([
            'message' => 'No exam results found',
        ], 404);
    }

    $totalPossibleScore = collect($result->exam_questions)
        ->flatMap(function ($examQuestion) {
            return $examQuestion->questions ?? collect();
        })
        ->sum(function ($question) {
            return (float) ($question->score ?? 0);
        });

    $result->total_score2 = $totalPossibleScore;

    return response()->json($result);
}




public function downloadExamResults($masterId)
{
    $result = ExamResultMaster::where('masterId', $masterId)
        ->with([
            'client.admissions',
            'client.passport',
            'exam.course',
        ])
        ->first();

    if (!$result) {
        return response()->json([
            'message' => 'No exam results found',
        ], 404);
    }

    // Active (non-soft-deleted) questions for this exam: [questionId => score]
    $activeQuestions = Questions::whereHas('questions', function ($query) use ($result) {
            $query->where('examId', $result->examId);
        })
        ->pluck('score', 'questionId');

    $obtainable = $activeQuestions->sum();

    // Candidate's score: only active questions, counted once each
    $total = ExamResult::where('masterId', $masterId)
        ->whereIn('questionId', $activeQuestions->keys())
        ->get()
        ->groupBy('questionId')
        ->sum(fn ($rows) => (float) $rows->max('score'));

    $result->total_score = (float) $total;
    $result->obtainable_score = (float) $obtainable;

    $pdf = \PDF::loadView('pdf.test_report', [
        'results' => $result,
    ]);

    return $pdf->stream('result-slip.pdf');
}

    // ------------------------------------------------------------------
    // Student exam flow
    // ------------------------------------------------------------------

    /**
     * Start (or resume) an exam attempt for the logged-in student.
     * Returns the questions WITHOUT answers and a server-side deadline.
     */
    public function startExam(Request $request, $examId)
    {
        $clientId = optional($request->user())->client_id;
        if (! $clientId) {
            return response()->json(['message' => 'Only registered students can take exams. Please log in with your student account.'], 403);
        }

        $exam = CBT::find($examId);
        if (! $exam) {
            return response()->json(['message' => 'Exam not found.'], 404);
        }

        $now = Carbon::now();

        $session = ExamSession::where('examId', $exam->examId)
            ->where('clientId', $clientId)
            ->whereNull('submittedAt')
            ->orderBy('sessionId')
            ->first();

        if ($session && $exam->status !== 'active') {
            return response()->json(['message' => 'This exam has been closed by the administrator.'], 403);
        }

        if (! $session) {
            if ($reason = $this->examEligibilityError($clientId, $exam, $now)) {
                return response()->json(['message' => $reason], 403);
            }

            $minutes = (int) $exam->timeAllowed;

            ExamSession::create([
                'examId' => $exam->examId,
                'clientId' => $clientId,
                'seed' => random_int(1, 2147483646),
                'startedAt' => $now,
                'endsAt' => $minutes > 0 ? $now->copy()->addMinutes($minutes) : null,
            ]);

            // If two tabs started at the same moment, keep only the first session.
            $open = ExamSession::where('examId', $exam->examId)
                ->where('clientId', $clientId)
                ->whereNull('submittedAt')
                ->orderBy('sessionId')
                ->get();
            $session = $open->first();
            if ($open->count() > 1) {
                ExamSession::whereIn('sessionId', $open->slice(1)->pluck('sessionId'))->delete();
            }
        }

        $questions = $this->studentQuestions($exam, (int) $session->seed);

        if (empty($questions)) {
            return response()->json(['message' => 'This exam has no questions yet. Please contact the administrator.'], 422);
        }

        return response()->json([
            'sessionId' => $session->sessionId,
            'exam' => [
                'examId' => $exam->examId,
                'examName' => $exam->examName,
                'details' => $exam->details,
                'timeAllowed' => (int) $exam->timeAllowed,
            ],
            'serverTime' => $now->getTimestampMs(),
            'endsAt' => $session->endsAt ? $session->endsAt->getTimestampMs() : null,
            'questions' => $questions,
        ]);
    }

    /**
     * Questions for a student: no isCorrect, minimal fields, stable order per attempt.
     */
    private function studentQuestions(CBT $exam, int $seed): array
    {
        $examQuestions = ExamQuestions::where('examId', $exam->examId)
            ->orderBy('examQuestionId')
            ->with([
                'question' => fn ($q) => $q->select('questionId', 'question'),
                'question.options' => fn ($q) => $q->select('optionId', 'questionId', 'optionDetail')->orderBy('optionId'),
            ])
            ->get(['examQuestionId', 'questionId'])
            ->filter(fn ($eq) => $eq->question !== null)
            ->unique('questionId');

        $questions = $examQuestions->map(function ($eq) use ($exam, $seed) {
            $options = $eq->question->options
                ->map(fn ($o) => ['optionId' => $o->optionId, 'optionDetail' => $o->optionDetail])
                ->values()
                ->all();

            if ((int) $exam->isRandom === 1) {
                $options = $this->seededShuffle($options, $seed + (int) $eq->questionId);
            }

            return [
                'questionId' => $eq->question->questionId,
                'question' => $eq->question->question,
                'options' => $options,
            ];
        })->values()->all();

        if ((int) $exam->isShuffle === 1) {
            $questions = $this->seededShuffle($questions, $seed);
        }

        return $questions;
    }

    /**
     * Same order every time for the same seed, so a reload doesn't reshuffle.
     */
    private function seededShuffle(array $items, int $seed): array
    {
        $randomizer = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));

        return $randomizer->shuffleArray($items);
    }

    /**
     * Same rules as the "my exams" list. Returns null when the student may start.
     */
    private function examEligibilityError($clientId, CBT $exam, Carbon $now): ?string
    {
        if ($exam->status !== 'active') {
            return 'This exam is not active.';
        }

        $admitted = DB::table('admissions')
            ->where('client_id', $clientId)
            ->where('cohort_id', $exam->cohortId)
            ->where('status', 'ADMITTED')
            ->whereNull('deleted_at')
            ->whereExists(function ($q) use ($exam) {
                $q->select(DB::raw(1))
                    ->from('payments')
                    ->whereColumn('payments.admission_number', 'admissions.admission_number')
                    ->where('payments.course_id', $exam->courseId);
            })
            ->exists();

        if (! $admitted) {
            return 'You are not registered for this exam.';
        }

        $payment = Payments::where('client_id', $clientId)
            ->where('course_id', $exam->courseId)
            ->get()
            ->last();

        if (! $payment || $payment->part_payment < $payment->amount) {
            return 'Your payment for this course is incomplete. Please complete payment to take this exam.';
        }

        if ($exam->examDate && $exam->examTime) {
            $opensAt = Carbon::parse($exam->examDate . ' ' . $exam->examTime);
            if ($now->lt($opensAt)) {
                return 'This exam is not yet available. It opens on ' . $opensAt->format('j M Y, g:i A') . '.';
            }
        }

        $attempts = ExamResultMaster::where('examId', $exam->examId)->where('clientId', $clientId)->count();
        $retakes = (int) optional(ExamRetake::where('examId', $exam->examId)->where('clientId', $clientId)->first())->retake_count;

        if ($attempts >= 1 + $retakes) {
            return 'You have already taken this exam and have no retakes left.';
        }

        return null;
    }

    private function submitResponse(CBT $exam, ExamResultMaster $master, bool $alreadySubmitted = false): array
    {
        $canSeeResult = (int) $exam->canSeeResult !== 0;

        return [
            'message' => $alreadySubmitted ? 'Exam already submitted.' : 'Exam submitted successfully.',
            'alreadySubmitted' => $alreadySubmitted,
            'masterId' => $master->masterId,
            'canSeeResult' => $canSeeResult,
            'totalScore' => $canSeeResult ? (float) $master->total_score : null,
        ];
    }

    /**
     * Admin: remove several questions from an exam at once.
     */
    public function bulkDeleteQuestions(Request $request)
    {
        $data = $request->validate([
            'examId' => 'required|exists:cbt_exams,examId',
            'questionIds' => 'required|array|min:1|max:1000',
            'questionIds.*' => 'integer',
        ], [
            'questionIds.required' => 'Select at least one question to delete.',
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['questionIds'])));

        try {
            $result = DB::transaction(fn () => $this->removeQuestionsFromExam((int) $data['examId'], $ids));
        } catch (\Throwable $e) {
            \Log::error('Bulk delete questions failed: ' . $e->getMessage());

            return response()->json(['message' => 'Failed to delete the selected questions. Nothing was changed.'], 500);
        }

        $count = $result['removed'];

        return response()->json(array_merge([
            'message' => $count . ' question' . ($count === 1 ? '' : 's') . ' deleted from this exam.',
        ], $result));
    }

    /**
     * Unlinks questions from one exam. A question record (and its options) is only
     * physically deleted when no other exam uses it (e.g. a cloned exam) and no
     * student has answered it, so existing results are never wiped.
     */
    private function removeQuestionsFromExam(int $examId, array $questionIds): array
    {
        $linked = ExamQuestions::where('examId', $examId)
            ->whereIn('questionId', $questionIds)
            ->pluck('questionId')
            ->unique()
            ->values();

        if ($linked->isEmpty()) {
            return ['removed' => 0, 'deleted' => 0, 'kept' => 0];
        }

        ExamQuestions::where('examId', $examId)->whereIn('questionId', $linked)->delete();

        $usedElsewhere = ExamQuestions::whereIn('questionId', $linked)->pluck('questionId')->unique();
        $answered = ExamResult::whereIn('questionId', $linked)->distinct()->pluck('questionId');

        $deletable = $linked->diff($usedElsewhere)->diff($answered)->values();

        if ($deletable->isNotEmpty()) {
            QuestionOptions::whereIn('questionId', $deletable)->delete();
            Questions::whereIn('questionId', $deletable)->delete();
        }

        return [
            'removed' => $linked->count(),
            'deleted' => $deletable->count(),
            'kept' => $linked->count() - $deletable->count(),
        ];
    }

// Bulk import questions
public function importQuestions(Request $request)
{
    $request->validate([
        'file' => 'required|file|extensions:xlsx,xls,csv|max:10240',
        'examId' => 'required|exists:cbt_exams,examId',
    ], [
        'file.required' => 'Please select a file to upload.',
        'file.extensions' => 'Only .xlsx, .xls or .csv files are allowed. Download the template from the questions page.',
        'file.max' => 'The file is too large. The maximum size is 10MB.',
        'examId.required' => 'No exam was selected for this upload.',
        'examId.exists' => 'The selected exam no longer exists.',
    ]);

    $file = $request->file('file');
    $readerType = match (strtolower($file->getClientOriginalExtension())) {
        'xlsx' => \Maatwebsite\Excel\Excel::XLSX,
        'xls' => \Maatwebsite\Excel\Excel::XLS,
        default => \Maatwebsite\Excel\Excel::CSV,
    };

    try {
        $sheets = Excel::toCollection(new QuestionsImport(), $file, null, $readerType);
    } catch (\Throwable $e) {
        \Log::error('Bulk question upload: could not read file - ' . $e->getMessage());

        return response()->json([
            'message' => 'We could not read this file. Make sure it is a valid Excel/CSV file and is not password-protected.',
        ], 422);
    }

    $result = QuestionsImport::parse($sheets);

    if (! empty($result['errors'])) {
        return response()->json([
            'message' => 'No questions were uploaded. Fix the rows below and upload again.',
            'row_errors' => $result['errors'],
        ], 422);
    }

    if (empty($result['questions'])) {
        return response()->json([
            'message' => 'The file has no questions. Fill in the "Questions" sheet below the header row.',
        ], 422);
    }

    try {
        QuestionsImport::save($request->examId, $result['questions']);
    } catch (\Throwable $e) {
        \Log::error('Bulk question upload: save failed - ' . $e->getMessage());

        return response()->json([
            'message' => 'Something went wrong while saving the questions. Nothing was saved, please try again.',
        ], 500);
    }

    $count = count($result['questions']);

    return response()->json([
        'message' => $count . ' question' . ($count === 1 ? '' : 's') . ' uploaded successfully.',
        'count' => $count,
        'total_score' => array_sum(array_column($result['questions'], 'score')),
    ]);
}



}
