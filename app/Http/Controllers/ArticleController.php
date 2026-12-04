<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Services\DitheredImageConverter;
use App\Support\PrinterText;
use Illuminate\Support\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ArticleController extends Controller
{
    /** @var list<int> */
    private const PER_PAGE_OPTIONS = [10, 25, 50, 100];

    public function __construct(private DitheredImageConverter $imageConverter)
    {
    }

    public function index(Request $request): View
    {
        $perPage = $request->integer('per_page', self::PER_PAGE_OPTIONS[0]);

        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::PER_PAGE_OPTIONS[0];
        }

        $articles = Article::query()
            ->select(['A_id', 'Approved', 'Headline', 'Pic', 'Text', 'Author', 'Date'])
            ->with('author:id,name')
            ->withCount('tracking')
            ->withMax('tracking', 'created_at')
            ->orderByDesc('Date')
            ->orderByDesc('A_id')
            ->paginate($perPage)
            ->withQueryString();

        $articles->getCollection()->each(function (Article $article): void {
            $hasPicture = filled($article->Pic)
                && Str::startsWith($article->Pic, 'article-pics/')
                && Storage::disk('local')->exists($article->Pic);

            $article->setAttribute('hasPicture', $hasPicture);
            $article->setAttribute(
                'pictureVersion',
                $hasPicture ? Storage::disk('local')->lastModified($article->Pic) : null,
            );
        });

        return view('admin.articles', [
            'articles' => $articles,
            'perPage' => $perPage,
            'perPageOptions' => self::PER_PAGE_OPTIONS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['author' => $request->user()->id]);

        $attributes = $this->validatedArticle($request);
        $attributes['Approved'] = true;
        $newPicture = $this->storePicture($request);
        $attributes['Pic'] = $newPicture;

        try {
            Article::query()->create($attributes);
        } catch (\Throwable $exception) {
            $this->deletePicture($newPicture);

            throw $exception;
        }

        return redirect()
            ->route('admin.articles')
            ->with('status', 'Article created.');
    }

    public function update(Request $request, Article $article): RedirectResponse
    {
        $attributes = $this->validatedArticle($request);
        $newPicture = $this->storePicture($request);
        $oldPicture = $article->Pic;

        if ($newPicture !== null) {
            $attributes['Pic'] = $newPicture;
        }

        try {
            $article->update($attributes);
        } catch (\Throwable $exception) {
            $this->deletePicture($newPicture);

            throw $exception;
        }

        if ($newPicture !== null) {
            $this->deletePicture($oldPicture);
        }

        return redirect()
            ->route('admin.articles')
            ->with('status', 'Article updated.');
    }

    public function updateApproval(Request $request, Article $article): RedirectResponse
    {
        $validated = $request->validate([
            'approved' => ['required', 'boolean'],
        ]);

        $article->update(['Approved' => $validated['approved']]);

        return redirect()
            ->route('admin.articles')
            ->with('status', 'Article approval updated.');
    }

    public function picture(Article $article)
    {
        abort_unless(
            filled($article->Pic)
            && Str::startsWith($article->Pic, 'article-pics/')
            && Storage::disk('local')->exists($article->Pic),
            404,
        );

        return Storage::disk('local')->response($article->Pic);
    }

    public function rotatePicture(Request $request, Article $article): RedirectResponse
    {
        $validated = $request->validate([
            'direction' => ['required', 'in:left,right'],
        ]);

        abort_unless(
            filled($article->Pic)
            && Str::startsWith($article->Pic, 'article-pics/')
            && Storage::disk('local')->exists($article->Pic),
            404,
        );

        $rotated = $this->imageConverter->rotate(
            Storage::disk('local')->get($article->Pic),
            $validated['direction'],
        );

        if (! Storage::disk('local')->put($article->Pic, $rotated)) {
            throw new \RuntimeException('Unable to save the rotated article picture.');
        }

        return redirect()
            ->route('admin.articles')
            ->with('status', sprintf('Picture rotated %s.', $validated['direction']));
    }

    public function destroy(Article $article): RedirectResponse
    {
        $picture = $article->Pic;
        $article->delete();
        $this->deletePicture($picture);

        return redirect()
            ->route('admin.articles')
            ->with('status', 'Article deleted.');
    }

    /**
     * @return array{Approved: bool, Headline: string|null, Text: string|null, Author: int, Date: \Illuminate\Support\Carbon}
     */
    private function validatedArticle(Request $request): array
    {
        $this->rejectPhpOversizedPicture($request);

        $validated = $request->validate([
            'headline' => ['nullable', 'string', 'max:64'],
            'pic' => [
                'nullable',
                'file',
                'image',
                'mimes:jpg,jpeg,png,gif,webp,avif',
                'max:'.config('instazine.image_upload_kilobytes_max'),
            ],
            'text' => ['nullable', 'string'],
            'author' => ['required', 'integer', 'exists:users,id'],
            'date' => ['required', 'date'],
            'timezone' => ['required', 'timezone'],
        ], [
            'pic.max' => $this->pictureFileSizeMessage(),
            'pic.uploaded' => 'The image was rejected because the server could not accept the upload. The file may exceed the 32 MB limit.',
        ]);

        return [
            'Approved' => $request->boolean('approved'),
            'Headline' => PrinterText::clean($validated['headline']),
            'Text' => PrinterText::clean($validated['text']),
            'Author' => $validated['author'],
            'Date' => Carbon::parse($validated['date'], $validated['timezone'])->utc(),
        ];
    }

    private function storePicture(Request $request): ?string
    {
        return $request->hasFile('pic')
            ? $this->storeConvertedPicture($request->file('pic'))
            : null;
    }

    private function pictureFileSizeMessage(): string
    {
        $maximumMegabytes = (int) config('instazine.image_upload_kilobytes_max') / 1024;

        return sprintf(
            'The image was rejected because its file size exceeds the %g MB limit.',
            $maximumMegabytes,
        );
    }

    private function rejectPhpOversizedPicture(Request $request): void
    {
        $picture = $request->file('pic');

        if ($picture?->getError() === UPLOAD_ERR_INI_SIZE) {
            throw ValidationException::withMessages([
                'pic' => 'The image was rejected because its file size exceeds the 32 MB limit.',
            ]);
        }
    }

    private function storeConvertedPicture(\Illuminate\Http\UploadedFile $picture): string
    {
        $path = 'article-pics/'.Str::uuid().'.bmp';
        Storage::disk('local')->put($path, $this->imageConverter->convert($picture));

        return $path;
    }

    private function deletePicture(?string $path): void
    {
        if (filled($path) && Str::startsWith($path, 'article-pics/')) {
            Storage::disk('local')->delete($path);
        }
    }
}
