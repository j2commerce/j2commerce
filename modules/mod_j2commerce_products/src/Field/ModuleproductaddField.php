<?php

/**
 * @package     J2Commerce
 * @subpackage  mod_j2commerce_products
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Module\Products\Site\Field;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Field\Modal\ProductMultiselectField;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

class ModuleproductaddField extends ProductMultiselectField
{
    protected $type = 'Moduleproductadd';

    protected function getInput()
    {
        $this->loadJavaScript();

        $html       = $this->getParentModalInput();
        $productIds = array_values(array_filter(array_map('intval', (array) $this->value), static fn (int $id): bool => $id > 0));

        $html .= '<div id="' . $this->id . '_table" tabindex="-1">';

        if ($productIds !== []) {
            $html .= $this->renderProductTable($this->getValueTitles(), $productIds);
        } else {
            $html .= '<div class="my-2">' . Text::_('COM_J2COMMERCE_NO_PRODUCTS_SELECTED') . '</div>';
        }

        $html .= '</div><div id="' . $this->id . '_status" class="visually-hidden" role="status"></div>';

        return $html;
    }

    private function getParentModalInput(): string
    {
        if (empty($this->layout)) {
            throw new \UnexpectedValueException(\sprintf('%s has no layout assigned.', $this->name));
        }

        if (method_exists('\Joomla\CMS\Form\FormField', 'collectLayoutData')) {
            $data = $this->collectLayoutData();
        } else {
            $data = $this->getLayoutData();
        }

        return $this->getRenderer($this->layout)->render($data);
    }

    private function renderProductTable(array $products, array $productIds): string
    {
        Factory::getApplication()->getDocument()->getWebAssetManager()
            ->registerAndUseStyle('com_j2commerce.editview', 'media/com_j2commerce/css/administrator/editview.css');

        $fieldName   = htmlspecialchars($this->name, ENT_QUOTES, 'UTF-8');
        $clearTitle  = htmlspecialchars(Text::_('COM_J2COMMERCE_PRODUCT_CLEAR'), ENT_QUOTES, 'UTF-8');
        $clearAll    = htmlspecialchars(Text::_('COM_J2COMMERCE_PRODUCTS_CLEAR_ALL'), ENT_QUOTES, 'UTF-8');

        $html = '<div class="j2commerce-product-edit-form pt-3"><table class="table table-sm">'
            . '<caption class="caption-top"><span class="badge text-bg-info me-2 px-2">' . \count($productIds) . '</span><strong>' . Text::_('COM_J2COMMERCE_SELECTED_PRODUCTS') . '</strong></caption>'
            . '<thead><tr>'
            . '<th scope="col" class="w-10">' . Text::_('COM_J2COMMERCE_PRODUCT_FIELD_ID') . '</th>'
            . '<th scope="col">' . Text::_('COM_J2COMMERCE_PRODUCT_FIELD_NAME') . '</th>'
            . '<th scope="col" class="text-end w-6"><span class="visually-hidden">' . Text::_('COM_J2COMMERCE_REMOVE') . '</span>'
            . '<button type="button" class="btn btn-sm btn-soft-danger" data-j2c-clear-all title="' . $clearAll . '"><span class="icon-trash" aria-hidden="true"></span></button></th>'
            . '</tr></thead><tbody>';

        foreach ($productIds as $index => $productId) {
            $productName = htmlspecialchars(isset($products[$productId]) ? (string) $products[$productId]->title : (string) $productId, ENT_QUOTES, 'UTF-8');
            $nameId      = $this->id . '_name_' . $index;

            $html .= '<tr>'
                . '<td>' . $productId . '</td>'
                . '<td id="' . $nameId . '">' . $productName
                . '<input type="hidden" name="' . $fieldName . '[' . $index . ']" value="' . $productId . '" id="' . $this->id . '_hidden_' . $index . '" data-title="' . $productName . '"></td>'
                . '<td class="text-end"><button type="button" class="btn btn-sm btn-soft-danger" data-j2c-remove="' . $productId . '" aria-describedby="' . $nameId . '" title="' . $clearTitle . '"><span class="icon-trash" aria-hidden="true"></span></button></td>'
                . '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    protected function loadJavaScript()
    {
        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->registerAndUseScript(
            'lib_j2commerce.modal-multiselect-field',
            'lib_j2commerce/modal-multiselect-field.min.js',
            [],
            ['type' => 'module'],
            ['core']
        );

        Text::script('COM_J2COMMERCE_SELECTED_PRODUCTS');
        Text::script('COM_J2COMMERCE_PRODUCT_FIELD_ID');
        Text::script('COM_J2COMMERCE_PRODUCT_FIELD_NAME');
        Text::script('COM_J2COMMERCE_PRODUCTS_CLEAR_ALL');
        Text::script('COM_J2COMMERCE_PRODUCT_CLEAR');
        Text::script('COM_J2COMMERCE_REMOVE');
        Text::script('COM_J2COMMERCE_NO_PRODUCTS_SELECTED');

        $fieldId   = json_encode((string) $this->id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $fieldName = json_encode((string) $this->name, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $initScript = <<<JS
        document.addEventListener('DOMContentLoaded', function() {
            const fieldId = {$fieldId};
            const fieldName = {$fieldName};
            const tableContainer = document.getElementById(fieldId + '_table');
            const status = document.getElementById(fieldId + '_status');

            if (!tableContainer || !window.initItemMultiField) return;

            const handler = window.initItemMultiField(fieldId);

            const announce = function(count) {
                if (status) {
                    status.textContent = count > 0
                        ? Joomla.Text._('COM_J2COMMERCE_SELECTED_PRODUCTS') + ' (' + count + ')'
                        : Joomla.Text._('COM_J2COMMERCE_NO_PRODUCTS_SELECTED');
                }
            };

            const removeButtons = () => Array.from(tableContainer.querySelectorAll('[data-j2c-remove]'));

            tableContainer.addEventListener('click', function(event) {
                if (event.target.closest('[data-j2c-clear-all]') && typeof window['clearAllItems_' + fieldId] === 'function') {
                    window['clearAllItems_' + fieldId]();
                    handler.customUpdateTable([]);
                    tableContainer.focus();
                    return;
                }

                const removeBtn = event.target.closest('[data-j2c-remove]');
                const itemId = removeBtn ? parseInt(removeBtn.dataset.j2cRemove, 10) : 0;

                if (itemId > 0 && typeof window['removeItem_' + fieldId] === 'function') {
                    const position = removeButtons().indexOf(removeBtn);
                    window['removeItem_' + fieldId](itemId);
                    const remaining = removeButtons();
                    (remaining[Math.min(position, remaining.length - 1)] || tableContainer).focus();
                }
            });

            const trashButton = function(title, dataName, dataValue) {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-sm btn-soft-danger';
                btn.title = title;
                btn.dataset[dataName] = dataValue;
                const icon = document.createElement('span');
                icon.className = 'icon-trash';
                icon.setAttribute('aria-hidden', 'true');
                btn.appendChild(icon);
                return btn;
            };

            const headerCell = function(text, className) {
                const th = document.createElement('th');
                th.scope = 'col';
                if (className) th.className = className;
                if (text) th.textContent = text;
                return th;
            };

            handler.customUpdateTable = function(selectedItems) {
                const items = (selectedItems || [])
                    .map((item) => ({ id: parseInt(item.id, 10), title: String(item.title ?? '') }))
                    .filter((item) => item.id > 0);

                tableContainer.replaceChildren();
                announce(items.length);

                if (items.length === 0) {
                    const empty = document.createElement('div');
                    empty.className = 'my-2';
                    empty.textContent = Joomla.Text._('COM_J2COMMERCE_NO_PRODUCTS_SELECTED');
                    tableContainer.appendChild(empty);
                    return;
                }

                const wrapper = document.createElement('div');
                wrapper.className = 'j2commerce-product-edit-form pt-3';

                const table = document.createElement('table');
                table.className = 'table table-sm';

                const caption = document.createElement('caption');
                caption.className = 'caption-top';
                const badge = document.createElement('span');
                badge.className = 'badge text-bg-info me-2 px-2';
                badge.textContent = String(items.length);
                const captionStrong = document.createElement('strong');
                captionStrong.textContent = Joomla.Text._('COM_J2COMMERCE_SELECTED_PRODUCTS');
                caption.append(badge, captionStrong);

                const headerRow = document.createElement('tr');
                const thRemove = headerCell('', 'text-end w-6');
                const removeSr = document.createElement('span');
                removeSr.className = 'visually-hidden';
                removeSr.textContent = Joomla.Text._('COM_J2COMMERCE_REMOVE');
                thRemove.append(removeSr, trashButton(Joomla.Text._('COM_J2COMMERCE_PRODUCTS_CLEAR_ALL'), 'j2cClearAll', ''));
                headerRow.append(
                    headerCell(Joomla.Text._('COM_J2COMMERCE_PRODUCT_FIELD_ID'), 'w-10'),
                    headerCell(Joomla.Text._('COM_J2COMMERCE_PRODUCT_FIELD_NAME'), ''),
                    thRemove
                );

                const thead = document.createElement('thead');
                thead.appendChild(headerRow);

                const tbody = document.createElement('tbody');

                items.forEach((item, index) => {
                    const row = document.createElement('tr');
                    const nameId = fieldId + '_name_' + index;

                    const idCell = document.createElement('td');
                    idCell.textContent = String(item.id);

                    const nameCell = document.createElement('td');
                    nameCell.id = nameId;
                    nameCell.textContent = item.title;

                    const hiddenField = document.createElement('input');
                    hiddenField.type = 'hidden';
                    hiddenField.name = fieldName + '[' + index + ']';
                    hiddenField.value = String(item.id);
                    hiddenField.id = fieldId + '_hidden_' + index;
                    hiddenField.setAttribute('data-title', item.title);
                    nameCell.appendChild(hiddenField);

                    const actionCell = document.createElement('td');
                    actionCell.className = 'text-end';
                    const removeBtn = trashButton(Joomla.Text._('COM_J2COMMERCE_PRODUCT_CLEAR'), 'j2cRemove', String(item.id));
                    removeBtn.setAttribute('aria-describedby', nameId);
                    actionCell.appendChild(removeBtn);

                    row.append(idCell, nameCell, actionCell);
                    tbody.appendChild(row);
                });

                table.append(caption, thead, tbody);
                wrapper.appendChild(table);
                tableContainer.appendChild(wrapper);
            };
        });
JS;

        $wa->addInlineScript($initScript, ['type' => 'text/javascript']);
    }
}
