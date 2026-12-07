<?php

namespace App\Http\Controllers;

use App\Models\UserGuide;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserGuideController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('UserGuide/Index', [
            'guides' => UserGuide::with('uploader:id,name')
                ->latest()
                ->get(['id', 'title', 'description', 'file_name', 'file_size', 'target_role', 'uploaded_by', 'created_at'])
                // Only a PDF or plain text can actually be read in the browser;
                // an Office file in an iframe is a blank frame or a download
                // prompt, so the card offers View for those two and Download
                // for the rest.
                ->map(fn (UserGuide $guide) => $guide->setAttribute('viewable', $this->inlineType($guide) !== null)),
            'canManage' => $request->user()->can('manage_user_guide'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'target_role' => ['required', 'string', 'in:all,manager,admin'],
            'file' => ['required', 'file', 'mimes:pdf,txt,doc,docx,ppt,pptx', 'max:20480'],
        ]);

        $file = $request->file('file');
        $path = $file->store('user-guides', 'local');

        UserGuide::create([
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'target_role' => $validated['target_role'],
            'file_path' => $path,
            'file_name' => $file->getClientOriginalName(),
            'file_size' => $this->humanSize($file->getSize()),
            'uploaded_by' => $request->user()->id,
        ]);

        return back()->with('success', 'User guide uploaded.');
    }

    public function download(UserGuide $userGuide): StreamedResponse
    {
        abort_unless(Storage::disk('local')->exists($userGuide->file_path), 404);

        return Storage::disk('local')->download($userGuide->file_path, $userGuide->file_name);
    }

    /**
     * Serve the file INLINE so it can be read in the page instead of being
     * downloaded. Restricted to PDF and plain text: nothing else in the
     * accepted formats renders in a browser, and keeping the whitelist narrow
     * — with the Content-Type set by us and `nosniff` — means no uploaded file
     * is ever served inline as something a browser would execute (a .txt
     * holding HTML still shows as text).
     */
    public function view(UserGuide $userGuide): StreamedResponse
    {
        $type = $this->inlineType($userGuide);

        abort_unless($type !== null, 404);
        abort_unless(Storage::disk('local')->exists($userGuide->file_path), 404);

        return Storage::disk('local')->response($userGuide->file_path, $userGuide->file_name, [
            'Content-Type' => $type,
            'Content-Disposition' => 'inline; filename="'.addslashes($userGuide->file_name).'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The Content-Type a guide is served inline as, or null when it cannot be viewed. */
    private function inlineType(UserGuide $guide): ?string
    {
        return match (strtolower(pathinfo((string) $guide->file_name, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'txt' => 'text/plain; charset=utf-8',
            default => null,
        };
    }

    public function destroy(UserGuide $userGuide): RedirectResponse
    {
        if (Storage::disk('local')->exists($userGuide->file_path)) {
            Storage::disk('local')->delete($userGuide->file_path);
        }

        $userGuide->delete();

        return back()->with('success', 'User guide deleted.');
    }

    private function humanSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;

        return round($bytes / (1024 ** $i), 1).' '.$units[$i];
    }
}
