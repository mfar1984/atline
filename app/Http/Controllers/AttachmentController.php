<?php

namespace App\Http\Controllers;

use App\Http\Controllers\External\AttachmentController as ExternalAttachmentController;
use App\Models\Attachment;

/**
 * Attachment links used on the project and asset pages.
 *
 * Same access rules and storage handling as External > Attachments; only where the
 * user lands after deleting differs.
 */
class AttachmentController extends ExternalAttachmentController
{
    public function destroy(Attachment $attachment)
    {
        $this->authorizeAttachment($attachment, true);
        $this->attachmentService->delete($attachment);

        if (request()->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Attachment deleted successfully.');
    }
}
