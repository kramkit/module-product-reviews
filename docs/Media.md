# Review photos, video and product experience

Enable **Review Media** under Stores → Configuration → KramKit → Product Reviews & Q&A. The discussion and Magento catalog review switches also apply. Signed-in authors can open the contribution page from the product discussion and add to their own native review in its original store view. Contributions remain attached to the exact reviewed product and store. When a parent product shares reviews from an approved variant, its gallery can display that variant’s media. Media links recheck the parent’s catalog visibility and sharing configuration on every request.

## Product prompts

Physical products use fit, size, durability, compatibility and ownership-duration prompts. Virtual and downloadable products use compatibility and ownership duration. Use **Prompt Profiles by SKU** for store-specific profiles. Enter one exact SKU per line, using a profile of `general`, `apparel`, `parts` or `digital`.

The original response and selected unit are stored separately. An edit goes back to moderation. Published responses are filterable by topic. The photo, video and media-only filters count reviews. Each review counts once per matching facet.

## Files and rights

Each review can have up to three active uploads and each shopper can have up to 30 in one store. Uploads require a description and confirmation of permission to share the file until the shopper withdraws it. Supported inputs are JPEG and PNG photos up to 12 megapixels, and MP4 and MOV videos up to 20 seconds, approximately 1080p and 60 frames per second. Videos accept H.264, HEVC or MPEG-4 video and optionally AAC or supported PCM audio. Each file must be 16 MB or smaller. Set the PHP and web-server request limits accordingly, including the multipart overhead.

An upload is decoded in the operating system's temporary directory under a private, randomly named work directory. Photos yield JPEG renditions up to 1,280 pixels on the longest side. Videos yield H.264 MP4 renditions up to 960 pixels on the longest side. Video requires FFmpeg with libx264 and FFprobe available in `/usr/bin`, `/usr/local/bin` or `/opt/homebrew/bin`. PHP must permit `proc_open` for video processing. Host-level process isolation and regular media-library security updates remain the operator's responsibility.

No original is retained by the module. Re-encoding discards source metadata, unused streams and attached files. One processing request can run at a time through Magento's lock provider. Configure a shared provider for multiple application nodes. The maximum stored binary rendition is 3 MiB. The native database size, replication and backup policies apply. Ensure the configured packet limit can accommodate a 3 MiB parameter and SQL overhead. The module deletes its private work directory after each request. Use the host's normal temporary-directory expiry to cover interrupted PHP processes.

Video requires timed text cues. Enter start and end times in `MM:SS.mmm --> MM:SS.mmm` form, followed by caption text on the next line. Separate cues with a blank line. Include spoken content, meaningful sounds and visual details needed to understand the clip. The product page offers captions and a plain-text transcript.

## Moderation

Review publishers can inspect processed files and responses in the **Review Contributions** queue for assigned store views. Verify the sharing attestation, caption accuracy and content before publishing. The native review must first be approved and assigned to the originating store. For a shopper report, use the **Review abuse reports** link on the affected contribution to view the review's reports and appeals.

Declining or withdrawing a file removes the rendition, description, track and transcript transactionally. The item retains a decision record. Shopper withdrawal is available on the private contribution page. Native review, store, product or account deletion removes the related contributions through database constraints. Independently of the queue, the storefront rechecks the product, current store, native review and contribution visibility when serving media. Video supports byte-range requests. The browser receives no media requests for an empty gallery.
