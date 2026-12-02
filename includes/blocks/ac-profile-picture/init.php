<?php

namespace WicketAcc\Blocks\ProfilePicture;

use WicketAcc\Blocks;

// No direct access
defined('ABSPATH') || exit;

/**
 * Wicket Profile Picture Block.
 **/
class init extends Blocks
{
    /**
     * Constructor.
     */
    public function __construct(
        protected array $block = [],
        protected bool $is_preview = false,
        protected ?Blocks $blocks = null,
        protected int $pp_max_size = 1,
        protected string $pp_uploads_path = '',
        protected string $pp_uploads_url = '',
        protected array $pp_extensions = [],
        protected ?string $error_message = null,
        protected ?string $error_type = null
    ) {
        $this->block = $block;
        $this->is_preview = $is_preview;
        $this->blocks = $blocks ?? new Blocks();

        // Get max size from centralized helper (CF preferred, ACF fallback)
        $this->pp_max_size = absint(WACC()->getOption('acc_profile_picture_size', 1));

        // Ensure we have a valid max size (minimum 1MB)
        $this->pp_max_size = max(1, $this->pp_max_size);
        $this->pp_uploads_path = WICKET_ACC_UPLOADS_PATH . 'profile-pictures/';
        $this->pp_uploads_url = WICKET_ACC_UPLOADS_URL . 'profile-pictures/';
        $this->pp_extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

        // Display the block
        $this->display_block();
    }

    /**
     * Set error message and type.
     *
     * @param string $type Error type for categorization
     * @param string $message Error message to display
     * @return void
     */
    private function setError(string $type, string $message): void
    {
        $this->error_type = $type;
        $this->error_message = $message;
        WACC()->Log()->warning('Profile picture update failed.', [
            'source' => __CLASS__,
            'error_type' => $type,
            'message' => $message,
        ]);
    }

    /**
     * Display the block.
     *
     * @return void
     */
    protected function display_block()
    {
        // Process the form
        $process_form = $this->process_form();
        $remove_form = $this->remove_form();

        if ($process_form === false || $remove_form === false) {
            $error_args = [
                'error_message' => $this->error_message,
                'error_type' => $this->error_type,
                'pp_max_size' => $this->pp_max_size,
                'pp_extensions' => $this->pp_extensions,
            ];
            $this->blocks->render_template('profile-picture-change_error', $error_args);
        }

        if ($process_form === true) {
            $this->blocks->render_template('profile-picture-change_success');
        }

        // Get user profile picture

        $pp_profile_picture = WACC()->Profile()->getProfilePicture();
        $pp_is_custom = WACC()->Profile()->isCustomProfilePicture($pp_profile_picture);

        $args = [
            'is_custom'   => $pp_is_custom,
            'pp_url'      => $pp_profile_picture,
            'pp_max_size' => $this->pp_max_size,
        ];

        // Render block
        $this->blocks->render_template('profile-picture-change', $args);
    }

    /**
     * Process the form and save the profile picture.
     *
     * @return bool
     */
    public function process_form()
    {
        if (is_admin()) {
            return;
        }

        // No data? no action?
        if (!isset($_POST['action']) || $_POST['action'] !== 'wicket-acc-profile-picture-form') {
            return;
        }

        // Verify nonce before reading any other POST data
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'wicket-acc-profile-picture-form')) {
            $this->setError('security', __('Security verification failed. Please try again.', 'wicket-acc'));

            return false;
        }

        // Check if the file is set and valid
        if (!isset($_FILES['profile-image'])) {
            $this->setError('no_file', __('No file was selected for upload.', 'wicket-acc'));

            return false;
        }

        // Check for upload errors
        if ($_FILES['profile-image']['error'] !== UPLOAD_ERR_OK) {
            $upload_error_messages = [
                UPLOAD_ERR_INI_SIZE => __('The uploaded file exceeds the server\'s maximum file size limit.', 'wicket-acc'),
                UPLOAD_ERR_FORM_SIZE => __('The uploaded file exceeds the form\'s maximum file size limit.', 'wicket-acc'),
                UPLOAD_ERR_PARTIAL => __('The file was only partially uploaded. Please try again.', 'wicket-acc'),
                UPLOAD_ERR_NO_FILE => __('No file was uploaded.', 'wicket-acc'),
                UPLOAD_ERR_NO_TMP_DIR => __('Missing temporary folder on server.', 'wicket-acc'),
                UPLOAD_ERR_CANT_WRITE => __('Failed to write file to disk.', 'wicket-acc'),
                UPLOAD_ERR_EXTENSION => __('File upload stopped by extension.', 'wicket-acc'),
            ];
            $error_message = $upload_error_messages[$_FILES['profile-image']['error']] ?? __('Unknown upload error occurred.', 'wicket-acc');
            $this->setError('upload_error', $error_message);

            return false;
        }

        // Check if the file is empty
        if ($_FILES['profile-image']['size'] === 0) {
            $this->setError('empty_file', __('The uploaded file appears to be empty. Please select a valid image file.', 'wicket-acc'));

            return false;
        }

        // Get the extension and normalize file naming to lowercase before save
        $file_extension = WACC()->Profile()->normalizeProfilePictureExtension((string) $_FILES['profile-image']['name']);

        // Check if the file extension is allowed
        if (!in_array(strtolower($file_extension), array_map('strtolower', $this->pp_extensions))) {
            $this->setError('invalid_extension', sprintf(
                /* translators: %s: comma-separated list of allowed file extensions. */
                __('Invalid file format. Please upload a file with one of these extensions: %s', 'wicket-acc'),
                implode(', ', array_map('strtoupper', $this->pp_extensions))
            ));

            return false;
        }

        // Check if is a valid image
        if (@getimagesize($_FILES['profile-image']['tmp_name']) === false) {
            $this->setError('invalid_image', __('The uploaded file is not a valid image. Please upload a valid image file.', 'wicket-acc'));

            return false;
        }

        // Check if the file size is too big. pp_max_size is in MB
        if ($_FILES['profile-image']['size'] > $this->pp_max_size * 1024 * 1024) { // Convert MB to bytes
            $this->setError('file_too_large', sprintf(
                /* translators: %d: maximum allowed file size in megabytes. */
                __('The uploaded file is too large. Maximum file size allowed is %dMB.', 'wicket-acc'),
                $this->pp_max_size
            ));

            return false;
        }

        $profile_owner = $this->resolveProfilePictureOwner();
        if ($profile_owner === null) {
            $this->setError('invalid_user', __('Could not determine the current user for this upload.', 'wicket-acc'));

            return false;
        }

        $file_owner = $profile_owner['person_uuid'] !== '' ? $profile_owner['person_uuid'] : (string) $profile_owner['user_id'];
        if ($file_owner === '') {
            $this->setError('invalid_user', __('Could not determine a valid profile picture filename.', 'wicket-acc'));

            return false;
        }

        $upload_meta = WACC()->Profile()->buildProfilePictureUploadMeta((string) $_FILES['profile-image']['name'], $file_owner);
        $file_extension = $upload_meta['extension'];
        $normalized_filename = $upload_meta['filename'];

        $file_path = $this->pp_uploads_path . $normalized_filename;
        $this->deleteExistingProfilePictures($profile_owner['identifiers']);

        // No matter whats the file name, rename it to the normalized owner identifier.
        $_FILES['profile-image']['name'] = $normalized_filename;
        $_FILES['profile-image']['full_path'] = $normalized_filename;

        // Create subfolder if it doesn't exist
        if (!file_exists($this->pp_uploads_path)) {
            wp_mkdir_p($this->pp_uploads_path);
        }

        // Move the file to the uploads directory, move_uploaded_file
        $movefile = move_uploaded_file($_FILES['profile-image']['tmp_name'], $file_path);

        if (!$movefile) {
            $this->setError('file_move_error', __('Failed to save the uploaded file. Please try again.', 'wicket-acc'));

            return false;
        }

        // Crop to square
        $file_path_crop = $this->crop_center_of_rectangle_from_file($file_path, $file_path);

        // Check for errors
        if ($file_path_crop === false) {
            @unlink($file_path);
            @unlink($file_path_crop);
            $this->setError('crop_error', __('Failed to process the image. Please try uploading a different image.', 'wicket-acc'));

            return false;
        }

        // Replace with cropped file
        unlink($file_path);

        $movefile = rename($file_path_crop, $file_path);

        // Check for errors
        if (!$movefile) {
            $this->setError('file_replace_error', __('Failed to finalize the image processing. Please try again.', 'wicket-acc'));

            return false;
        }

        $profile_photo_url = WACC()->Profile()->getProfilePicture($profile_owner['user_id']);
        if ($profile_photo_url) {
            /*
             * @var string|null $profile_image_url URL of the updated profile image, or null if not set.
             */
            WACC()->Profile()->syncProfileImageToMdp($profile_photo_url);
            do_action('wicket/acc/profile/edit/profile_image_updated', $profile_photo_url);
        }

        WACC()->Log()->info('Profile picture updated successfully.', [
            'source' => __CLASS__,
            'user_id' => $profile_owner['user_id'],
            'person_uuid' => $profile_owner['person_uuid'],
            'profile_photo_url' => $profile_photo_url,
        ]);

        return true;
    }

    /**
     * Process the remove form and delete the profile picture.
     *
     * @return bool
     */
    public function remove_form()
    {
        if (is_admin()) {
            return;
        }

        // No data? no action?
        if (!isset($_POST['action']) || $_POST['action'] !== 'wicket-acc-profile-picture-remove-form') {
            return;
        }

        // Verify nonce before reading any other POST data
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'wicket-acc-profile-picture-remove-form')) {
            $this->setError('security', __('Security verification failed. Please try again.', 'wicket-acc'));

            return false;
        }

        $profile_image_operation = sanitize_text_field(wp_unslash($_POST['profile-image-operation'] ?? ''));
        if ($profile_image_operation !== 'delete') {
            $this->setError('invalid_action', __('Invalid profile image operation.', 'wicket-acc'));

            return false;
        }

        $profile_owner = $this->resolveProfilePictureOwner();
        if ($profile_owner === null) {
            $this->setError('invalid_user', __('Could not determine the current user for this request.', 'wicket-acc'));

            return false;
        }

        $this->deleteExistingProfilePictures($profile_owner['identifiers']);

        /*
         * @var string|null $profile_image_url URL of the updated profile image, or null if not set.
         */
        $mdp_sync_success = WACC()->Profile()->clearProfileImageFromMdp();

        $delete_webhook_payload = [
            'event' => 'deleted',
            'profile_image_url' => null,
            'user_id' => $profile_owner['user_id'],
            'person_uuid' => $profile_owner['person_uuid'],
            'mdp_sync_success' => $mdp_sync_success,
            'timestamp' => time(),
        ];

        // Backwards-compatible action name used by existing integrations.
        do_action('wicket/acc/profile/edit/profile_image_updated', null);
        // Explicit delete action to simplify downstream webhook wiring.
        do_action('wicket/acc/profile/edit/profile_image_deleted', $delete_webhook_payload);

        if (!$mdp_sync_success) {
            $this->setError('mdp_sync_error', __('Profile image was removed locally, but clearing the MDP URL failed. Please try again.', 'wicket-acc'));

            return false;
        }

        WACC()->Log()->info('Profile picture removed successfully.', [
            'source' => __CLASS__,
            'user_id' => $profile_owner['user_id'],
            'person_uuid' => $profile_owner['person_uuid'],
        ]);

        return true;
    }

    /**
     * Resolve the current logged-in user and normalized profile picture identifiers.
     *
     * @return array<string, mixed>|null
     */
    private function resolveProfilePictureOwner(): ?array
    {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return null;
        }

        $user = get_user_by('id', $user_id);
        if (!$user instanceof \WP_User) {
            return null;
        }

        $person_uuid = sanitize_file_name((string) $user->user_login);
        $identifiers = array_values(array_filter(array_unique([
            $person_uuid,
            (string) $user_id,
        ])));

        return [
            'user_id' => $user_id,
            'person_uuid' => $person_uuid,
            'identifiers' => $identifiers,
        ];
    }

    /**
     * Delete any existing profile pictures for the provided identifiers.
     *
     * @param array<int, string> $identifiers
     * @return void
     */
    private function deleteExistingProfilePictures(array $identifiers): void
    {
        WACC()->Profile()->deleteProfilePicturesByIdentifiers($identifiers);
    }

    /**
     * Crop square from the center of an image file.
     *
     * @param string $src_file    Path to the source image file.
     * @param string $destination_file    Path to save the cropped image.
     * @return string|false       Path to the cropped image file on success, false on failure.
     */
    protected function crop_center_of_rectangle_from_file($src_file, $destination_file)
    {
        [$src_width, $src_height] = getimagesize($src_file);

        // Could we get the dimensions?
        if ($src_width === false || $src_height === false) {
            return false;
        }

        // Determine the crop dimensions
        if ($src_width > $src_height) {
            $crop_x = ($src_width - $src_height) / 2;
            $crop_y = 0;
            $crop_size = $src_height;
        } else {
            $crop_x = 0;
            $crop_y = ($src_height - $src_width) / 2;
            $crop_size = $src_width;
        }

        if (!function_exists('wp_crop_image')) {
            include ABSPATH . 'wp-admin/includes/image.php';
        }

        // Crop the image using wp_crop_image
        $cropped_file = wp_crop_image($src_file, $crop_x, $crop_y, $crop_size, $crop_size, $crop_size, $crop_size, false, $destination_file);

        if (is_wp_error($cropped_file) || $cropped_file === false) {
            return false;
        }

        return $cropped_file;
    }
}
