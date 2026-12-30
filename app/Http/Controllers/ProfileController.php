<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

// A basic, read-only view of what is stored. There is no login: it is for looking, not for changing anything.
class ProfileController extends Controller
{
    // a page listing the stored profiles; ?q= searches them by username or name (Laravel Scout)
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $profiles = $search === ''
            ? Profile::orderBy('username')->limit(100)->get()
            : Profile::search($search)->take(100)->get();

        return view('profiles.index', [
            'profiles' => $profiles,
            'total' => Profile::count(),
            'search' => $search,
        ]);
    }

    // one profile as JSON: the public profile fields, and when it was last tried, last saved and why it last failed
    public function show(string $username): JsonResponse
    {
        $profile = Profile::where('username', $username)->firstOrFail();

        return response()->json([
            'username' => $profile->username,
            'name' => $profile->display_name,
            'onlyfans_id' => $profile->onlyfans_id,
            'verified' => $profile->is_verified,
            'joined' => $profile->joined_at?->toDateString(),
            'location' => $profile->location,
            'website' => $profile->website,
            'avatar' => $profile->avatar_url,
            'header' => $profile->header_url,
            'likes' => $profile->likes,
            'revision' => $profile->revision,
            'posts' => $profile->posts_count,
            'photos' => $profile->photos_count,
            'videos' => $profile->videos_count,
            'media' => $profile->media_count,
            'last_attempt_at' => $profile->last_attempt_at?->toIso8601String(),
            'last_success_at' => $profile->last_success_at?->toIso8601String(),
            'last_error' => $profile->last_error,
            'next_refresh_at' => $profile->next_refresh_at?->toIso8601String(),
        ]);
    }
}
