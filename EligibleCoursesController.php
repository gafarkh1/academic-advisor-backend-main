<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log; // <-- لا تنس إضافة هذا السطر


use App\Models\Student; //ga


class EligibleCoursesController extends Controller
{

public function getEligibleCoursesForAll(Request $request)
    {
        Log::info('--- EligibleCourses API (ALL STUDENTS): START ---');

        // جلب جميع الطلاب مع بيانات الخطة الدراسية والمواد والمتطلبات المسبقة
        $students = Student::with(['degree.courses.prerequisites', 'courses'])->get();
        Log::info('Found ' . $students->count() . ' students in total.');

        $result = [];

        foreach ($students as $student) {
            Log::info("Processing student ID: {$student->id}");

            // 1. المواد المنجزة
            $completedCoursesIds = $student->courses()
                                           ->wherePivot('status', 'completed')
                                           ->pluck('courses.id');
            Log::info(' -> Completed courses: ' . $completedCoursesIds->implode(', '));

            // 2. جميع مواد الخطة
            $allDegreeCourses = $student->degree->courses()->with('prerequisites')->get();

            // 3. المواد المتبقية
            $remainingCourses = $allDegreeCourses->whereNotIn('id', $completedCoursesIds);

            // 4. فلترة المواد المؤهلة
            $eligibleCourses = $remainingCourses->filter(function ($course) use ($completedCoursesIds) {
                $prerequisiteIds = $course->prerequisites->pluck('id');

                if ($prerequisiteIds->isEmpty()) {
                    return true;
                }

                $missingPrerequisites = $prerequisiteIds->diff($completedCoursesIds);
                return $missingPrerequisites->isEmpty();
            });

            // إضافة النتيجة لمصفوفة الإخراج
            $result[] = [
                'student_id' => $student->id,
                'student_name' => $student->student_name,
                'eligible_courses' => $eligibleCourses->values()->map(function ($course) {
                    return [
                        'id' => $course->id,
                        'course_name' => $course->course_name
                    ];
                }),
            ];
        }

        Log::info('--- EligibleCourses API (ALL STUDENTS): FINISHED ---');

        return response()->json($result);
    }





    public function getEligibleCourses(Request $request)
    {
        Log::info('--- EligibleCourses API: START ---');
        $student = Auth::user()->student;

        if (!$student) {
            Log::error('EligibleCourses API: Student profile not found for authenticated user.');
            return response()->json(['message' => 'Student profile not found.'], 404);
        }

        // 1. لنرَ ما هي المواد التي يعتبرها النظام "منجزة"
        $completedCoursesIds = $student->courses()
                                       ->wherePivot('status', 'completed')
                                       ->pluck('courses.id');
        Log::info('Step 1: Found ' . $completedCoursesIds->count() . ' completed courses. IDs: ' . $completedCoursesIds->implode(', '));


        // 2. لنرَ كل مواد الخطة الدراسية
        $allDegreeCourses = $student->degree->courses()->with('prerequisites')->get();
        Log::info('Step 2: Found ' . $allDegreeCourses->count() . ' total courses for the degree.');


        // 3. لنرَ المواد المتبقية
        $remainingCourses = $allDegreeCourses->whereNotIn('id', $completedCoursesIds);
        Log::info('Step 3: Found ' . $remainingCourses->count() . ' remaining courses after removing completed ones.');


        // 4. الآن سنقوم بالفلترة وسنرى لماذا يتم قبول أو رفض كل مادة
        Log::info('--- Step 4: Filtering eligible courses... ---');
        $eligibleCourses = $remainingCourses->filter(function ($course) use ($completedCoursesIds) {

            $prerequisiteIds = $course->prerequisites->pluck('id');

            Log::info("Checking course: '{$course->course_name}'");

            if ($prerequisiteIds->isEmpty()) {
                Log::info(" -> Status: ACCEPTED (No prerequisites)");
                return true;
            }

            $missingPrerequisites = $prerequisiteIds->diff($completedCoursesIds);

            if ($missingPrerequisites->isEmpty()) {
                Log::info(" -> Status: ACCEPTED (All prerequisites met)");
                return true;
            } else {
                Log::info(" -> Status: REJECTED (Missing prerequisites. Needed: " . $prerequisiteIds->implode(', ') . ", Missing: " . $missingPrerequisites->implode(', ') . ")");
                return false;
            }
        });
        Log::info('--- Filtering finished. Found ' . $eligibleCourses->count() . ' eligible courses. ---');

        return response()->json($eligibleCourses->values());
    }

 public function getStudentsCoursesInfo(Request $request)
    {
        Log::info('--- Students Courses API: START ---');

        // جلب جميع الطلاب مع العلاقات الضرورية
        $students = Student::with(['degree.courses.prerequisites', 'courses'])->get();
        Log::info('Found ' . $students->count() . ' students in total.');

        $result = [];

        foreach ($students as $student) {
            Log::info("Processing student ID: {$student->id}");

            // المواد حسب الحالة من pivot
            $completedCourses = $student->courses()
                                        ->wherePivot('status', 'completed')
                                        ->withPivot('grade')
                                        ->get();

            $failedCourses = $student->courses()
                                     ->wherePivot('status', 'failed')
                                     ->withPivot('grade')
                                     ->get();

            $inProgressCourses = $student->courses()
                                         ->wherePivot('status', 'in_progress')
                                         ->withPivot('grade')
                                         ->get();

            // تحديد المواد المؤهلة (eligible) بنفس الطريقة السابقة
            $completedCoursesIds = $completedCourses->pluck('id');
            $allDegreeCourses = $student->degree?->courses()->with('prerequisites')->get() ?? collect();
            $remainingCourses = $allDegreeCourses->whereNotIn('id', $completedCoursesIds);

            $eligibleCourses = $remainingCourses->filter(function ($course) use ($completedCoursesIds) {
                $prerequisiteIds = $course->prerequisites->pluck('id');
                if ($prerequisiteIds->isEmpty()) {
                    return true;
                }
                $missingPrerequisites = $prerequisiteIds->diff($completedCoursesIds);
                return $missingPrerequisites->isEmpty();
            });

            // بناء JSON لكل طالب
            $result[] = [
                'student_id' => $student->id,
                'student_name' => $student->student_name,
                'eligible_courses' => $eligibleCourses->values()->map(fn($course) => [
                    'id' => $course->id,
                    'course_name' => $course->course_name,
                ]),
                'failed_courses' => $failedCourses->map(fn($course) => [
                    'id' => $course->id,
                    'course_name' => $course->course_name,
                    'grade' => $course->pivot->grade,
                ]),
                'in_progress_courses' => $inProgressCourses->map(fn($course) => [
                    'id' => $course->id,
                    'course_name' => $course->course_name,
                    'grade' => $course->pivot->grade,
                ]),
            ];
        }

        Log::info('--- Students Courses API: FINISHED ---');

        return response()->json($result);
    }

}