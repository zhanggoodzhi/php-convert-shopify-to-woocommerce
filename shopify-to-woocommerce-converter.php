<?php
/**
 * Plugin Name: Shopify to WooCommerce CSV Converter
 * Description: 将Shopify CSV转换为WooCommerce格式
 * Version: 1.0
 * Author: Your Name
 */

// 防止直接访问
if (!defined('ABSPATH')) {
    exit;
}

class ShopifyToWooCommerceConverter
{

    public function __construct()
    {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_post_convert_csv', array($this, 'handle_csv_conversion'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
    }

    /**
     * 添加管理菜单
     */
    public function add_admin_menu()
    {
        add_submenu_page(
            'edit.php?post_type=product',
            'Shopify CSV Converter',
            'CSV Converter',
            'manage_woocommerce',
            'shopify-csv-converter',
            array($this, 'admin_page')
        );
    }

    /**
     * 排队脚本
     */
    public function enqueue_scripts($hook)
    {
        if ($hook !== 'product_page_shopify-csv-converter') {
            return;
        }

        wp_enqueue_style('converter-admin', plugin_dir_url(__FILE__) . 'style.css');
        wp_enqueue_script('converter-admin', plugin_dir_url(__FILE__) . 'script.js', array('jquery'), '1.0', true);
    }

    /**
     * 管理页面
     */
    public function admin_page()
    {
        ?>
        <div class="wrap">
            <h1>Shopify to WooCommerce CSV Converter</h1>

            <div class="card">
                <h2>Convert Shopify CSV to WooCommerce Format</h2>
                <form method="post" action="<?php echo admin_url('admin-post.php'); ?>" enctype="multipart/form-data">
                    <?php wp_nonce_field('convert_csv', 'csv_nonce'); ?>
                    <input type="hidden" name="action" value="convert_csv">

                    <table class="form-table">
                        <tr>
                            <th scope="row">
                                <label for="shopify_csv">Shopify CSV File</label>
                            </th>
                            <td>
                                <input type="file" name="shopify_csv" id="shopify_csv" accept=".csv" required>
                                <p class="description">Upload your Shopify products CSV file</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="output_filename">Output Filename</label>
                            </th>
                            <td>
                                <input type="text" name="output_filename" id="output_filename" value="woocommerce-products.csv"
                                    class="regular-text">
                                <p class="description">Name for the converted CSV file</p>
                            </td>
                        </tr>
                    </table>

                    <p class="submit">
                        <input type="submit" class="button-primary" value="Convert CSV">
                    </p>
                </form>
            </div>

            <?php if (isset($_GET['converted']) && $_GET['converted'] == '1'): ?>
                <div class="notice notice-success">
                    <p>CSV conversion completed successfully!</p>
                    <p><a href="<?php echo esc_url($_GET['file_url']); ?>" class="button">Download Converted File</a></p>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * 处理CSV转换
     */
    public function handle_csv_conversion()
    {
        // 验证nonce
        if (!wp_verify_nonce($_POST['csv_nonce'], 'convert_csv')) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_die('Insufficient permissions');
        }

        if (!isset($_FILES['shopify_csv'])) {
            wp_die('No file uploaded');
        }

        $file = $_FILES['shopify_csv'];

        // 验证文件类型
        if ($file['type'] !== 'text/csv' && $file['type'] !== 'application/vnd.ms-excel') {
            wp_die('Invalid file type. Please upload a CSV file.');
        }

        // 读取CSV文件
        $products = $this->read_shopify_csv($file['tmp_name']);

        // 转换数据
        $woo_records = $this->convert_to_woocommerce_format($products);

        // 生成CSV
        $output_file = $this->generate_csv($woo_records);

        // 重定向到成功页面
        $redirect_url = add_query_arg(array(
            'page' => 'shopify-csv-converter',
            'converted' => '1',
            'file_url' => esc_url($output_file)
        ), admin_url('edit.php?post_type=product'));

        wp_redirect($redirect_url);
        exit;
    }

    /**
     * 读取Shopify CSV文件
     */
    private function read_shopify_csv($file_path)
    {
        $products = array();

        if (($handle = fopen($file_path, 'r')) !== false) {
            // 读取标题行
            $headers = fgetcsv($handle);

            while (($row = fgetcsv($handle)) !== false) {
                $clean_row = array();

                // 清理BOM字符和处理列
                for ($i = 0; $i < count($headers); $i++) {
                    $clean_key = trim($headers[$i]);
                    // 移除BOM字符
                    $clean_key = preg_replace('/^[\x00-\x1f\x80-\xff]{0,3}/', '', $clean_key);
                    $clean_row[$clean_key] = isset($row[$i]) ? $row[$i] : '';
                }

                $handle_key = $clean_row['Handle'] ?? '';
                if (!empty($handle_key)) {
                    if (!isset($products[$handle_key])) {
                        $products[$handle_key] = array();
                    }
                    $products[$handle_key][] = $clean_row;
                }
            }

            fclose($handle);
        }

        return $products;
    }

    /**
     * 转换为WooCommerce格式
     */
    private function convert_to_woocommerce_format($product_groups)
    {
        $woo_records = array();

        foreach ($product_groups as $handle => $rows) {
            $main_row = $rows[0];

            // 跳过非active商品
            if (isset($main_row['Status']) && trim($main_row['Status']) !== 'active') {
                continue;
            }

            // 获取主SKU
            $main_sku = '';
            foreach ($rows as $row) {
                $variant_sku = isset($row['Variant SKU']) ? trim($row['Variant SKU']) : '';
                if ($variant_sku) {
                    $main_sku = $variant_sku;
                    break;
                }
            }
            // 如果所有变体都没有 SKU，则使用 Handle 的一部分或生成一个
            if (!$main_sku) {
                // 提取 Handle 中的產品編號部分（假設格式為 product-name-编号）
                $handle_parts = explode('-', string: $handle);
                if (count($handle_parts) > 1) {
                    $main_sku = end($handle_parts);
                } else {
                    // 如果無法從 Handle 提取，則使用前20個字符
                    $main_sku = substr($handle, 0, 20);
                }
            }

            // 获取所有变体
            $variants = array();
            foreach ($rows as $row) {
                $option1_value = isset($row['Option1 Value']) ? trim($row['Option1 Value']) : '';
                if ($option1_value) {
                    $variants[] = array(
                        'option1Value' => $option1_value,
                        'imageSrc' => $row['Variant Image'] ?? '',
                        'sku' => $row['Variant SKU'] ?? '',
                        'compareAtPrice' => $row['Variant Compare At Price'] ?? '',
                        'price' => $row['Variant Price'] ?? '',
                        'inventoryQty' => $row['Variant Inventory Qty'] ?? '0',
                        'weight' => trim($row['Variant Grams'] ?? ''),
                        'isVirtual' => ($row['Variant Requires Shipping'] ?? '') !== 'TRUE',
                        'barCode' => trim($row['Variant Barcode'] ?? '')
                    );
                }
            }

            if (empty($variants)) {
                error_log("商品 Handle \"{$handle}\" 无有效变体，跳过");
                continue;
            }

            // 收集所有变体的图片（用于主商品展示），并按 Image Position 排序
            $all_images = array();
            // 过滤掉没有图片的行
            $image_rows = array_filter($rows, function ($row) {
                return !empty($row['Image Src']);
            });

            usort($image_rows, function ($a, $b) {
                $pos_a = intval($a['Image Position'] ?? 0);
                $pos_b = intval($b['Image Position'] ?? 0);
                return $pos_a - $pos_b;
            });

            foreach ($image_rows as $row) {
                if (!empty($row['Image Src'])) {
                    $all_images[] = $row['Image Src'];
                }
            }

            $all_images = array_unique($all_images);

            // 主商品记录
            $main_product_record = array(
                'Type' => 'variable',
                'SKU' => $main_sku,
                'Name' => trim($main_row['Title'] ?? ''),
                'Description' => $this->build_description($main_row),
                'Published' => '1',
                'Attribute 1 name' => trim($main_row['Option1 Name'] ?? 'Color'),
                'Attribute 1 value(s)' => implode(', ', array_unique(array_column($variants, 'option1Value'))),
                'Attribute 1 visible' => '1',
                'Attribute 1 global' => '1',
                'Images' => implode(',', $all_images),
                'Regular price' => '',
                'Sale price' => '',
                'Stock' => '',
                'Backorders allowed?' => ($main_row['Variant Inventory Policy'] ?? '') === 'deny' ? '0' : '1',
                'Brands' => trim($main_row['Vendor'] ?? ''),
                'Categories' => trim($main_row['Type'] ?? ''),
                'Weight (g)' => trim($main_row['Variant Grams'] ?? ''),
                'Tags' => trim($main_row['Tags'] ?? ''),
                'Tax status' => ($main_row['Variant Taxable'] ?? '') === 'TRUE' ? 'taxable' : 'none',
                'Meta: _global_unique_id' => trim($main_row['Variant Barcode'] ?? ''),
                'Parent' => ''
            );

            // 添加自定义属性
            $attribute_map = array(
                array('name' => 'custom_type', 'value' => $main_row['Type'] ?? ''),
                array('name' => 'embellishment', 'value' => $main_row['Embellishment (product.metafields.custom.embellishment)'] ?? ''),
                array('name' => 'fabric', 'value' => $main_row['Fabric (product.metafields.custom.fabric)'] ?? ''),
                array('name' => 'hemline_train', 'value' => $main_row['Hemline/Train (product.metafields.custom.hemline_train)'] ?? ''),
                array('name' => 'neckline', 'value' => $main_row['Neckline (product.metafields.custom.neckline)'] ?? ''),
                array('name' => 'processing_days', 'value' => $main_row['Processing Days (product.metafields.custom.processing_days)'] ?? ''),
                array('name' => 'season', 'value' => $main_row['Season (product.metafields.custom.season)'] ?? ''),
                array('name' => 'shown_color', 'value' => $main_row['Shown Color (product.metafields.custom.shown_color)'] ?? ''),
                array('name' => 'silhouette', 'value' => $main_row['Silhouette (product.metafields.custom.silhouette)'] ?? ''),
                array('name' => 'sleeve', 'value' => $main_row['Sleeve (product.metafields.custom.sleeve)'] ?? '')
            );

            $attr_index = 2; // 从Attribute 2开始，因为Attribute 1已经被占用
            foreach ($attribute_map as $attr) {
                $processed_value = $this->process_attribute_value($attr['value']);
                if ($processed_value) {
                    $main_product_record["Attribute {$attr_index} name"] = $attr['name'];
                    $main_product_record["Attribute {$attr_index} value(s)"] = $processed_value;
                    $main_product_record["Attribute {$attr_index} visible"] = '0';
                    $main_product_record["Attribute {$attr_index} global"] = '1';
                    $attr_index++;
                }
            }

            $woo_records[] = $main_product_record;

            // 变体记录
            foreach ($variants as $variant) {
                $variant_name = trim($main_row['Title'] ?? '') . ' - ' . $variant['option1Value'];

                $woo_records[] = array(
                    'Type' => $variant['isVirtual'] ? 'variation, virtual' : 'variation',
                    'SKU' => '',
                    'Name' => $variant_name,
                    'Description' => '',
                    'Published' => '1',
                    'Attribute 1 name' => trim($main_row['Option1 Name'] ?? 'Color'),
                    'Attribute 1 value(s)' => $variant['option1Value'],
                    'Attribute 1 visible' => '',
                    'Attribute 1 global' => '1',
                    'Images' => $variant['imageSrc'],
                    'Regular price' => $variant['compareAtPrice'],
                    'Sale price' => $variant['price'],
                    'Stock' => $variant['inventoryQty'],
                    'Backorders allowed?' => '',
                    'Brands' => '',
                    'Categories' => '',
                    'Weight (g)' => $variant['weight'],
                    'Tags' => '',
                    'Tax status' => '',
                    'Meta: _global_unique_id' => $variant['barCode'],
                    'Parent' => $main_sku
                );
            }
        }

        return $woo_records;
    }

    /**
     * 处理属性值（ 如果包含换行符，处理为逗号分隔的格式）
     */
    private function process_attribute_value($value)
    {
        if (empty($value) || !trim($value)) {
            return '';
        }

        if (strpos($value, "\n") !== false) {
            $items = explode("\n", $value);
            $cleaned_items = array_filter(array_map('trim', $items), function ($item) {
                return !empty($item);
            });
            return implode(', ', $cleaned_items);
        }

        return trim($value);
    }

    /**
     * 构建描述
     */
    private function build_description($row)
    {
        return $row['Body (HTML)'] ?? '';
    }

    /**
     * 生成CSV文件
     */
    private function generate_csv($records)
    {
        $filename = sanitize_file_name($_POST['output_filename'] ?? 'woocommerce-products.csv');
        $upload_dir = wp_upload_dir();
        $file_path = $upload_dir['path'] . '/' . $filename;

        $headers = array(
            'Type',
            'SKU',
            'Name',
            'Description',
            'Published',
            'Attribute 1 name',
            'Attribute 1 value(s)',
            'Attribute 1 visible',
            'Attribute 1 global',
            'Attribute 2 name',
            'Attribute 2 value(s)',
            'Attribute 2 visible',
            'Attribute 2 global',
            'Attribute 3 name',
            'Attribute 3 value(s)',
            'Attribute 3 visible',
            'Attribute 3 global',
            'Attribute 4 name',
            'Attribute 4 value(s)',
            'Attribute 4 visible',
            'Attribute 4 global',
            'Attribute 5 name',
            'Attribute 5 value(s)',
            'Attribute 5 visible',
            'Attribute 5 global',
            'Attribute 6 name',
            'Attribute 6 value(s)',
            'Attribute 6 visible',
            'Attribute 6 global',
            'Attribute 7 name',
            'Attribute 7 value(s)',
            'Attribute 7 visible',
            'Attribute 7 global',
            'Attribute 8 name',
            'Attribute 8 value(s)',
            'Attribute 8 visible',
            'Attribute 8 global',
            'Attribute 9 name',
            'Attribute 9 value(s)',
            'Attribute 9 visible',
            'Attribute 9 global',
            'Attribute 10 name',
            'Attribute 10 value(s)',
            'Attribute 10 visible',
            'Attribute 10 global',
            'Attribute 11 name',
            'Attribute 11 value(s)',
            'Attribute 11 visible',
            'Attribute 11 global',
            'Images',
            'Regular price',
            'Sale price',
            'Stock',
            'Backorders allowed?',
            'Brands',
            'Categories',
            'Weight (g)',
            'Tags',
            'Tax status',
            'Meta: _global_unique_id',
            'Parent'
        );

        if (($handle = fopen($file_path, 'w')) !== false) {
            fputcsv($handle, $headers);

            foreach ($records as $record) {
                $row = array();
                foreach ($headers as $header) {
                    $row[] = $record[$header] ?? '';
                }
                fputcsv($handle, $row);
            }

            fclose($handle);
        }

        return $upload_dir['url'] . '/' . $filename;
    }
}

// 初始化插件
new ShopifyToWooCommerceConverter();