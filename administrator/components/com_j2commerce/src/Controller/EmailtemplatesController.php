<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Controller;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Helper\CoreTemplateSyncHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

/**
 * Emailtemplates Controller
 *
 * @since  6.0.0
 */
class EmailtemplatesController extends AdminController
{
    use WriteAccessTrait;

    protected string $writeAction = 'j2commerce.editsetup';

    /** export streams the current templates; import and importProcess write, so they stay gated. */
    protected function readTasks(): array
    {
        return [
            'display',
            'export',
        ];
    }

    /** Reading templates needs the same action as the list view and the single-template controller. */
    protected function readAction(): ?string
    {
        return 'j2commerce.viewsetup';
    }

    /**
     * The prefix to use with controller messages.
     *
     * @var    string
     * @since  6.0.0
     */
    protected $text_prefix = 'COM_J2COMMERCE';

    /**
     * Method to get a model object, loading it if required.
     *
     * @param   string  $name    The model name. Optional.
     * @param   string  $prefix  The class prefix. Optional.
     * @param   array   $config  Configuration array for model. Optional.
     *
     * @return  \Joomla\CMS\MVC\Model\BaseDatabaseModel  The model.
     *
     * @since   6.0.0
     */
    public function getModel($name = 'Emailtemplate', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    /**
     * Method to publish a list of records.
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function publish()
    {
        // Check for request forgeries.
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));

        // Get items to publish from the request.
        $cid   = $this->input->get('cid', [], 'array');
        $data  = ['publish' => 1, 'unpublish' => 0, 'archive' => 2, 'trash' => -2, 'report' => -3];
        $task  = $this->getTask();
        $value = \Joomla\Utilities\ArrayHelper::getValue($data, $task, 0, 'int');

        if (empty($cid)) {
            $this->setMessage(Text::_($this->text_prefix . '_NO_ITEM_SELECTED'), 'warning');
        } else {
            // Get the model.
            $model = $this->getModel();

            // Make sure the item ids are integers
            $cid = \Joomla\Utilities\ArrayHelper::toInteger($cid);

            // Publish the items.
            try {
                $model->publish($cid, $value);
                $ntext = $this->text_prefix;

                if ($value === 1) {
                    $ntext .= '_N_ITEMS_PUBLISHED';
                } elseif ($value === 0) {
                    $ntext .= '_N_ITEMS_UNPUBLISHED';
                } elseif ($value === 2) {
                    $ntext .= '_N_ITEMS_ARCHIVED';
                } else {
                    $ntext .= '_N_ITEMS_TRASHED';
                }

                $this->setMessage(Text::plural($ntext, \count($cid)));
            } catch (\Exception $e) {
                Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
                $this->setMessage(Text::_('COM_J2COMMERCE_ERR_GENERIC'), 'error');
            }
        }

        $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
    }

    /**
     * Method to unpublish a list of records.
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function unpublish()
    {
        $this->publish();
    }

    /**
     * Removes an item.
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function delete()
    {
        // Check for request forgeries
        Session::checkToken() or die(Text::_('JINVALID_TOKEN'));

        // Get items to remove from the request.
        $cid = $this->input->get('cid', [], 'array');

        if (!\is_array($cid) || \count($cid) < 1) {
            $this->setMessage(Text::_($this->text_prefix . '_NO_ITEM_SELECTED'), 'warning');
        } else {
            // Get the model.
            $model = $this->getModel();

            // Make sure the item ids are integers
            $cid = \Joomla\Utilities\ArrayHelper::toInteger($cid);

            // Remove the items.
            if ($model->delete($cid)) {
                $this->setMessage(Text::plural($this->text_prefix . '_N_ITEMS_DELETED', \count($cid)));
            } else {
                Log::add('emailtemplates.delete failed: ' . $model->getError(), Log::ERROR, 'com_j2commerce');
                $this->setMessage(Text::_('COM_J2COMMERCE_ERR_GENERIC'), 'error');
            }

            // Invoke the postDelete method to allow for the child class to access the model.
            $this->postDeleteHook($model, $cid);
        }

        $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
    }

    /**
     * Method to duplicate one or more records.
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function duplicate()
    {
        // Check for request forgeries
        Session::checkToken() or die(Text::_('JINVALID_TOKEN'));

        // Get items to duplicate from the request.
        $pks = $this->input->get('cid', [], 'array');

        if (empty($pks)) {
            $this->setMessage(Text::_($this->text_prefix . '_NO_ITEM_SELECTED'), 'warning');
        } else {
            // Get the model.
            $model = $this->getModel();

            // Make sure the item ids are integers
            $pks = \Joomla\Utilities\ArrayHelper::toInteger($pks);

            try {
                $model->duplicate($pks);
                $this->setMessage(Text::plural($this->text_prefix . '_N_ITEMS_DUPLICATED', \count($pks)));
            } catch (\Exception $e) {
                Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
                $this->setMessage(Text::_('COM_J2COMMERCE_ERR_GENERIC'), 'error');
            }
        }

        $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
    }

    /**
     * Check in of one or more records.
     *
     * @return  boolean  True on success
     *
     * @since   6.0.0
     */
    public function checkin()
    {
        // Check for request forgeries.
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));

        $ids    = $this->input->get('cid', [], 'post', 'array');
        $model  = $this->getModel();
        $return = $model->checkin($ids);

        if ($return === false) {
            // Checkin failed.
            Log::add('emailtemplates.checkin failed: ' . $model->getError(), Log::ERROR, 'com_j2commerce');
            $message = Text::sprintf('JLIB_APPLICATION_ERROR_CHECKIN_FAILED', Text::_('COM_J2COMMERCE_ERR_GENERIC'));
            $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false), $message, 'error');

            return false;
        }
        // Checkin succeeded.
        $message = Text::plural($this->text_prefix . '_N_ITEMS_CHECKED_IN', \count($ids));
        $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false), $message);

        return true;

    }

    /**
     * Method to save the submitted ordering values for records via AJAX.
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function saveOrderAjax()
    {
        $this->checkToken();

        // Get the input
        $pks   = $this->input->post->get('cid', [], 'array');
        $order = $this->input->post->get('order', [], 'array');

        // Sanitize the input
        $pks   = \Joomla\Utilities\ArrayHelper::toInteger($pks);
        $order = \Joomla\Utilities\ArrayHelper::toInteger($order);

        // Get the model
        $model = $this->getModel();

        // Save the ordering
        $return = $model->saveorder($pks, $order);

        if ($return) {
            echo '1';
        }

        // Close the application
        \Joomla\CMS\Factory::getApplication()->close();
    }

    /**
     * Method to reorder a single record.
     *
     * @return  boolean  True on success
     *
     * @since   6.0.0
     */
    public function reorder()
    {
        // Check for request forgeries.
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));

        $ids = $this->input->get('cid', [], 'post', 'array');
        $inc = $this->getTask() === 'orderup' ? -1 : 1;

        $model  = $this->getModel();
        $return = $model->reorder($ids, $inc);

        if ($return === false) {
            // Reorder failed.
            Log::add('emailtemplates.reorder failed: ' . $model->getError(), Log::ERROR, 'com_j2commerce');
            $message = Text::sprintf('JLIB_APPLICATION_ERROR_REORDER_FAILED', Text::_('COM_J2COMMERCE_ERR_GENERIC'));
            $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false), $message, 'error');

            return false;
        }
        // Reorder succeeded.
        $message = Text::_('JLIB_APPLICATION_SUCCESS_ITEM_REORDERED');
        $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false), $message);

        return true;

    }

    /**
     * Method to run batch operations.
     *
     * @param   object  $model  The model.
     *
     * @return  boolean   True if successful, false otherwise and the model will be set the error
     *
     * @since   6.0.0
     */
    public function batch($model = null)
    {
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));

        // Set the model
        $model = $this->getModel('Emailtemplate', '', []);

        // Preset the redirect
        $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));

        return parent::batch($model);
    }

    /**
     * Function that allows child controller access to model data
     * after the data has been deleted.
     *
     * @param   \Joomla\CMS\MVC\Model\BaseDatabaseModel  $model  The data model object.
     * @param   integer[]                                $ids    The array of ids for items being deleted.
     *
     * @return  void
     *
     * @since   6.0.0
     */
    protected function postDeleteHook(\Joomla\CMS\MVC\Model\BaseDatabaseModel $model, $ids = null)
    {
    }

    /** Pin (or unpin via the unsetDefault task) a single email template as the fallback. */
    public function setDefault(): void
    {
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));

        $cid   = $this->input->get('cid', [], 'array');
        $cid   = \Joomla\Utilities\ArrayHelper::toInteger($cid);
        $value = $this->getTask() === 'unsetDefault' ? 0 : 1;

        if (empty($cid)) {
            $this->setMessage(Text::_($this->text_prefix . '_NO_ITEM_SELECTED'), 'warning');
        } else {
            try {
                $this->getModel('Emailtemplates')->setDefault((int) $cid[0], $value);
                $this->setMessage(Text::_(
                    $value === 1
                        ? 'COM_J2COMMERCE_EMAILTEMPLATE_DEFAULT_SET_SUCCESS'
                        : 'COM_J2COMMERCE_EMAILTEMPLATE_DEFAULT_REMOVED'
                ));
            } catch (\Exception $e) {
                Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
                $this->setMessage(Text::_('COM_J2COMMERCE_ERR_GENERIC'), 'error');
            }
        }

        $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
    }

    public function unsetDefault(): void
    {
        $this->setDefault();
    }

    /** Export selected email templates as a JSON file download. */
    public function export(): void
    {
        Session::checkToken() or die(Text::_('JINVALID_TOKEN'));

        // Requires core.edit, as syncCore() already does.
        if (!Factory::getApplication()->getIdentity()->authorise('core.edit', 'com_j2commerce')) {
            $this->setMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');
            $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
            return;
        }

        $cid = $this->input->get('cid', [], 'array');
        $cid = \Joomla\Utilities\ArrayHelper::toInteger($cid);

        if (empty($cid)) {
            $this->setMessage(Text::_($this->text_prefix . '_NO_ITEM_SELECTED'), 'warning');
            $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
            return;
        }

        $db    = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_emailtemplates'))
            ->whereIn($db->quoteName('j2commerce_emailtemplate_id'), $cid);
        $db->setQuery($query);
        $items = $db->loadAssocList();

        $exportFields = ['subject', 'body', 'body_source', 'body_source_file', 'custom_css', 'email_type', 'receiver_type', 'language', 'orderstatus_id', 'group_id', 'paymentmethod', 'shippingmethod', 'enabled', 'ordering'];
        $exportData   = [];

        foreach ($items as $item) {
            $row = [];
            foreach ($exportFields as $field) {
                if (\array_key_exists($field, $item)) {
                    $row[$field] = $item[$field];
                }
            }
            $exportData[] = $row;
        }

        $json = json_encode([
            'version'   => '6.0',
            'type'      => 'j2commerce_emailtemplates',
            'exported'  => date('c'),
            'templates' => $exportData,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        // json_encode returns false on malformed UTF-8, which body and custom_css can carry.
        // Under strict_types that false would reach strlen() below as a TypeError mid-response.
        if ($json === false) {
            Log::add('emailtemplates.export: ' . json_last_error_msg(), Log::ERROR, 'com_j2commerce');
            $this->setMessage(Text::_('COM_J2COMMERCE_ERR_GENERIC'), 'error');
            $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
            return;
        }

        $filename = 'j2commerce-emailtemplates-' . date('Y-m-d') . '.json';

        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . \strlen($json));
        echo $json;
        Factory::getApplication()->close();
    }

    /** Show an upload form for importing email templates. */
    public function import(): void
    {
        $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=emailtemplates&layout=import', false));
    }

    /** Process the uploaded import file. */
    public function importProcess(): void
    {
        Session::checkToken() or die(Text::_('JINVALID_TOKEN'));

        // Every imported row is a new record.
        if (!$this->app->getIdentity()->authorise('core.create', 'com_j2commerce')) {
            $this->setMessage(Text::_('JLIB_APPLICATION_ERROR_CREATE_RECORD_NOT_PERMITTED'), 'error');
            $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
            return;
        }

        $file = $this->input->files->get('import_file');

        if (empty($file) || $file['error'] !== UPLOAD_ERR_OK) {
            $this->setMessage(Text::_('COM_J2COMMERCE_EMAILTEMPLATE_IMPORT_NO_FILE'), 'error');
            $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
            return;
        }

        // An unreadable upload makes file_get_contents return false, which under strict_types
        // would reach json_decode() as a TypeError instead of the invalid-file branch below.
        $content = file_get_contents($file['tmp_name']);
        $data    = $content === false ? null : json_decode($content, true);

        if (!$data || !isset($data['type']) || $data['type'] !== 'j2commerce_emailtemplates' || empty($data['templates'])) {
            $this->setMessage(Text::_('COM_J2COMMERCE_EMAILTEMPLATE_IMPORT_INVALID'), 'error');
            $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
            return;
        }

        // Import writes through the same Table the edit form uses, so the email_type format,
        // receiver_type / body_source allow-lists and the body_source_file confinement in
        // EmailtemplateTable::check() apply to an imported row exactly as they do to a saved one.
        $table         = $this->getModel()->getTable();
        $allowedFields = ['subject', 'body', 'body_source', 'body_source_file', 'custom_css', 'email_type', 'receiver_type', 'language', 'orderstatus_id', 'group_id', 'paymentmethod', 'shippingmethod', 'enabled', 'ordering'];
        $imported      = 0;
        $skipped       = 0;

        // The edit form holds a file-based body source to core.admin; an import writes the same field
        $canUseFileSource = $this->app->getIdentity()->authorise('core.admin');

        foreach ($data['templates'] as $template) {
            $row = [];
            foreach ($allowedFields as $field) {
                // check() hands most of these to trim()/str_starts_with(), which reject a
                // non-string under strict_types, so a hand-built file would lose the row
                // rather than import the value the old insertObject() path accepted.
                $value       = $template[$field] ?? '';
                $row[$field] = \is_scalar($value) ? (string) $value : '';
            }

            // language is echoed unescaped in the admin list; constrain it to the two shapes
            // a language tag can legitimately take rather than trust the imported file.
            if ($row['language'] !== '*' && !preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', (string) $row['language'])) {
                $row['language'] = '*';
            }

            // Clear on the privilege, not on the pairing — body_source has more than one file-ish value
            if (!$canUseFileSource) {
                $row['body_source_file'] = '';

                if ($row['body_source'] === 'file') {
                    $row['body_source'] = 'visual';
                }
            }

            // An imported row repeats the identity fields of whatever it was exported from, so
            // it is stamped as the merchant's own: Sync Core owns the rows it named, never this.
            $row['core_key'] = CoreTemplateSyncHelper::MERCHANT_KEY;

            // reset() restores each column's raw schema default. Two of those need correcting
            // before the row is bound: the primary key is deliberately left alone, so the second
            // row of an import would update the first row's record instead of inserting; and
            // created_on becomes the literal string CURRENT_TIMESTAMP, which store()'s
            // empty-or-zero-date guard does not replace and a strict-mode server rejects.
            // modified_on needs no such handling because store() always restamps it.
            $table->reset();
            $table->j2commerce_emailtemplate_id = 0;
            $table->created_on                  = '';

            try {
                if ($table->bind($row) && $table->check() && $table->store()) {
                    $imported++;
                } else {
                    $skipped++;
                    Log::add('emailtemplates.import skipped a row: ' . $table->getError(), Log::WARNING, 'com_j2commerce');
                }
            } catch (\Throwable $e) {
                $skipped++;
                Log::add('emailtemplates.import skipped a row: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
            }
        }

        $this->setMessage(Text::sprintf('COM_J2COMMERCE_EMAILTEMPLATE_IMPORT_SUCCESS', $imported));
        $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
    }

    /** Overwrite the core email templates' body/body_json with the currently-installed .html presets. */
    public function syncCore(): void
    {
        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));

        $user = $this->app->getIdentity();

        if (!$user || $user->guest || (int) $user->id === 0) {
            $this->app->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=emailtemplates', false));
            return;
        }

        if (!$user->authorise('core.edit', 'com_j2commerce')) {
            $this->app->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=emailtemplates', false));
            return;
        }

        try {
            $results = (new CoreTemplateSyncHelper())->syncEmailTemplates();
            $updated = \count(array_filter($results, static fn (array $result): bool => $result['status'] === 'updated'));
            $created = \count(array_filter($results, static fn (array $result): bool => $result['status'] === 'created'));
            $skipped = \count($results) - $updated - $created;

            $this->setMessage(Text::sprintf('COM_J2COMMERCE_EMAILTEMPLATE_SYNC_CORE_RESULT', $updated, $created, $skipped));
        } catch (\Throwable $e) {
            Log::add('Core email template sync failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->setMessage(Text::_('COM_J2COMMERCE_ERR_GENERIC'), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false));
    }
}
