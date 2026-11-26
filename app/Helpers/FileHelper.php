<?php

namespace App\Helpers;

use App\Models\File;
use \Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\ImageManager;
use Spatie\PdfToImage\Pdf;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

/**
 * @package App\Helpers
 */
class FileHelper
{
    /**
     * Allowed upload types: file extension => MIME types detected from the file content.
     * Both must match, so a renamed file (e.g. script.php -> photo.jpg) or an active
     * format such as SVG/HTML is rejected.
     */
    const ALLOWED_FILE_TYPES = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'mp3' => ['audio/mpeg'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
        'ogg' => ['audio/ogg', 'video/ogg', 'application/ogg'],
        'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
        'aac' => ['audio/aac', 'audio/x-aac', 'audio/x-hx-aac-adts'],
        'mp4' => ['video/mp4'],
        'webm' => ['video/webm', 'audio/webm'],
        'mov' => ['video/quicktime'],
        'pdf' => ['application/pdf'],
    ];

    /**
     * @param \Illuminate\Http\UploadedFile $file
     * @param string $uploadPath
     * @param string $thumbnailPath
     *
     * @return \App\Models\File
     * @throws \Illuminate\Validation\ValidationException
     */
    public static function createFile(UploadedFile $file, $uploadPath, $thumbnailPath = null)
    {
        self::ensureAllowedFileTypes([$file]);

        $path = $file->store($uploadPath);

        $record = File::create([
            'filename' => $file->getClientOriginalName(),
            'path' => $path,
            'content_type' => $file->getMimeType(),
            'size' => $file->getSize(),
        ]);

        if ($thumbnailPath) {
            $thumbnailFilePath = self::generateThumbnail($record, $thumbnailPath);

            if ($thumbnailFilePath) {
                $record->update(['thumbnail' => $thumbnailFilePath]);
            }
        }

        return $record;
    }

    /**
     * @param \App\Models\File $file
     *
     * @return \App\Models\File
     */
    public static function replicateFile(File $file)
    {
        $fileName = pathinfo($file->path, PATHINFO_FILENAME);
        $newFilePath = str_replace($fileName, Str::random(40), $file->path);
        Storage::copy($file->path, $newFilePath);

        $newFile = $file->replicate();
        $newFile->path = $newFilePath;
        $newFile->save();

        return $newFile;
    }

    /**
     * @param File $file
     * @param string $thumbnailFilePath
     *
     * @return string|null
     * @throws \Spatie\PdfToImage\Exceptions\PdfDoesNotExist
     */
    public static function generateThumbnail(File $file, $thumbnailFilePath)
    {
        $thumbnailImage = $file->id . '.jpg';
        $thumbnailFile = $thumbnailFilePath . '/' . $thumbnailImage;
        $destinationPath = storage_path('app/') . $file->path;
        $thumbnailPath = storage_path('app/') . $thumbnailFilePath;
        $thumbnailFileFullPath = storage_path('app/') . $thumbnailFile;

        if (!file_exists($destinationPath)){
            return null;
        }

        if (!file_exists($thumbnailPath)) {
            mkdir($thumbnailPath);
        }

        if (str_contains($file->content_type, 'image')) {
            $driver = config('image.driver') === 'gd' ? GdDriver::class : ImagickDriver::class;
            ImageManager::usingDriver($driver)
                ->decodePath($destinationPath)
                ->resize(320, 240)
                ->save($thumbnailFileFullPath, quality: 90);
            return $thumbnailFile;
        } elseif ($file->content_type === 'video/mp4') {
            FFMpeg::open($file->path)
            ->getFrameFromSeconds(1)
            ->export()
            ->save($thumbnailFile);
            
            return $thumbnailFile;
        } elseif ($file->content_type === 'application/pdf') {
            $pdf = new Pdf($destinationPath);
            $pdf->setResolution(48);
            $pdf->saveImage($thumbnailFileFullPath);
            return $thumbnailFile;
        }

        return null;
    }

    /**
     * @param \Illuminate\Http\UploadedFile $file
     *
     * @return boolean
     */
    public static function isAllowedFileType(UploadedFile $file)
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $allowedMimeTypes = self::ALLOWED_FILE_TYPES[$extension] ?? [];

        return in_array($file->getMimeType(), $allowedMimeTypes, true);
    }

    /**
     * Reject the request when any uploaded file (e.g. $request->allFiles()) has a type that is not allowed.
     *
     * @param array $files
     *
     * @return void
     * @throws \Illuminate\Validation\ValidationException
     */
    public static function ensureAllowedFileTypes(array $files)
    {
        foreach (Arr::flatten($files) as $file) {
            if ($file instanceof UploadedFile && !self::isAllowedFileType($file)) {
                throw ValidationException::withMessages([
                    'file' => 'The uploaded file type is not allowed.',
                ]);
            }
        }
    }
}
