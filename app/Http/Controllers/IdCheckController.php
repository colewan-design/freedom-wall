<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class IdCheckController extends Controller
{
    /**
     * Suggestions only — the field stays free text so nobody is locked out.
     */
    private const COURSES = [
        'BS Agriculture',
        'BS Agribusiness',
        'BS Agricultural and Biosystems Engineering',
        'BS Forestry',
        'BS Environmental Science',
        'BS Food Technology',
        'BS Nutrition and Dietetics',
        'BS Hospitality Management',
        'BS Entrepreneurship',
        'BS Nursing',
        'Doctor of Veterinary Medicine',
        'BS Information Technology',
        'BS Biology',
        'BS Chemistry',
        'BS Mathematics',
        'BS Statistics',
        'BS Psychology',
        'BS Development Communication',
        'BA Communication',
        'BA English Language',
        'BA Filipino',
        'BA History',
        'BS Public Administration',
        'BS Criminology',
        'BEED — Elementary Education',
        'BSED — English',
        'BSED — Filipino',
        'BSED — Mathematics',
        'BSED — Science',
        'BSED — Social Studies',
        'BSED — Values Education',
        'BPEd — Physical Education',
        'BTLEd — Technology and Livelihood Education',
    ];

    /**
     * Benguet State University: the La Trinidad main campus and the
     * Buguias and Bokod satellite campuses.
     */
    private const CAMPUSES = [
        'La Trinidad',
        'Buguias',
        'Bokod',
    ];

    public function index(Request $request): Response
    {
        $user = $request->user();
        $isStudent = $user?->role === 'student';

        return Inertia::render('IdCheck/Index', [
            'courses' => self::COURSES,
            'campuses' => self::CAMPUSES,
            'defaults' => [
                'name' => $isStudent ? $user->name : '',
                'handle' => $isStudent ? '@'.$user->username : '',
            ],
            'caption' => "BSUkol ID CHECK 🪪 add yours!\n\n#BSUkol #IDCheck #BSUFreedomWall",
        ]);
    }
}
