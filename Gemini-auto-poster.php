<?php
/*
Plugin Name: Gemini AI Auto Poster Pro
Description: Версия 6.0. Google Gemini API + HTTP прокси.
Version: 6.0
Author: Gemini
*/
if (!defined('ABSPATH')) exit;

@ini_set('max_execution_time', '300');
@ini_set('memory_limit', '256M');
@set_time_limit(300);

class GeminiAIPoster {
    private $option_name = 'gemini_poster_settings';
    private $log_file;
    private $proxy_host = 'YOUR_PROXY_IP';
    private $proxy_port = 0;

        public function __construct() {
        $this->log_file = WP_CONTENT_DIR . '/gemini_poster.log';
        
        // 🔥 УДАЛЕНЫ лог-сообщения из конструктора.
        // Конструктор вызывается при КАЖДОМ запросе WP (AJAX, Heartbeat, Cron, REST),
        // поэтому отладочные записи здесь спамят в лог в фоновом режиме.
        // Если проверка пути всё ещё нужна, перенесите её в render_admin_page() или добавьте условие:
        // if (is_admin() && current_user_can('manage_options')) { ... }

        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
        add_action('wp_ajax_gemini_save_settings', array($this, 'ajax_save_settings'));
        add_action('wp_ajax_gemini_upload_csv', array($this, 'ajax_upload_csv'));
        add_action('wp_ajax_gemini_create_draft', array($this, 'ajax_create_draft'));
        add_action('wp_ajax_gemini_reset_csv', array($this, 'ajax_reset_csv'));
        add_action('wp_ajax_gemini_clear_logs', array($this, 'ajax_clear_logs'));
        add_action('add_meta_boxes', array($this, 'add_image_meta_box'));
        add_action('wp_ajax_process_image_attributes', array($this, 'ajax_process_image_attributes'));
    }

    // 🔥 НОВАЯ ФУНКЦИЯ: Очистка CSV поля от скрытых символов
    private function clean_csv_field($field) {
        if (!is_string($field)) {
            return '';
        }
        
        // Удаляем BOM (Byte Order Mark)
        $field = str_replace("\xEF\xBB\xBF", '', $field);
        
        // Удаляем невидимые символы (кроме обычных пробелов, табов и переносов)
        $field = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $field);
        
        // Удаляем лишние пробелы по краям
        $field = trim($field);
        
        // Нормализуем переносы строк
        $field = str_replace(array("\r\n", "\r"), "\n", $field);
        
        // Удаляем множественные пробелы внутри (опционально, можно закомментировать)
        // $field = preg_replace('/[ \t]+/', ' ', $field);
        
        return $field;
    }

    // 🔥 НОВАЯ ФУНКЦИЯ: Безопасное чтение CSV строки
    private function fgetcsv_safe($handle, $delimiter = ';', $enclosure = '"', $escape = '\\') {
        try {
            // 🔥 УВЕЛИЧИЛИ лимит с 1000 до 100000 символов
            $data = fgetcsv($handle, 100000, $delimiter, $enclosure, $escape);
            
            if ($data === false) {
                return false;
            }
            
            // Очищаем каждое поле
            $cleaned = array();
            foreach ($data as $field) {
                $cleaned[] = $this->clean_csv_field($field);
            }
            
            return $cleaned;
            
        } catch (Exception $e) {
            $this->log("❌ Ошибка чтения CSV: " . $e->getMessage());
            return false;
        }
    }

    public function add_admin_menu() {
        add_menu_page('Gemini Poster', 'Gemini AI Poster', 'manage_options', 'gemini-poster', array($this, 'render_admin_page'), 'dashicons-cloud', 25);
    }

   public function enqueue_assets($hook) {
    // 🔥 ВАЖНО: Загружаем стили и скрипты ТОЛЬКО на странице плагина
    if ($hook !== 'toplevel_page_gemini-poster') {
        return; 
    }
    
    // Подключаем Tailwind CSS
    wp_enqueue_style('gemini-style', 'https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css', array(), '2.2.19');
    
    // Подключаем axios с зависимостью от jquery
    wp_enqueue_script('gemini-js', 'https://cdn.jsdelivr.net/npm/axios/dist/axios.min.js', array('jquery'), '1.6.0', true);
    
    // 🔥 ДОБАВЛЯЕМ inline-скрипт для проверки загрузки axios
    $inline_script = "
    // Проверка что axios загружен
    if (typeof axios === 'undefined') {
        console.error('⚠️ axios не загружен! Пробуем загрузить вручную...');
        var script = document.createElement('script');
        script.src = 'https://cdn.jsdelivr.net/npm/axios/dist/axios.min.js';
        script.onload = function() { 
            console.log('✅ axios загружен вручную!');
            initGeminiData();
        };
        script.onerror = function() { 
            console.error('❌ Не удалось загрузить axios');
        };
        document.head.appendChild(script);
    } else {
        console.log('✅ axios уже загружен');
        initGeminiData();
    }
    
    function initGeminiData() {
        if (typeof geminiData !== 'undefined') {
            console.log('✅ geminiData загружен:', geminiData);
        } else {
            console.error('❌ geminiData ВСЁ ЕЩЁ не загружен!');
        }
    }
    ";
    wp_add_inline_script('gemini-js', $inline_script);
    
    // 🔥 Локализуем данные (ОБЯЗАТЕЛЬНО после wp_enqueue_script)
    wp_localize_script('gemini-js', 'geminiData', array(
        'ajaxurl' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('gemini_poster_nonce'),
        'pluginUrl' => plugin_dir_url(__FILE__),
        'currentHook' => $hook, // 🔥 Для отладки
        'l10n' => array(
            'saving' => '⏳ Сохранение...',
            'saved' => '✅ Настройки сохранены!',
            'error' => '❌ Ошибка: ',
            'securityError' => 'Ошибка безопасности',
            'axiosError' => 'Библиотека axios не загружена!'
        )
    ));
    
    // 🔥 Логируем успешную загрузку
    $this->log("📦 JS/CSS загружены для хука: $hook");
}

    public function render_admin_page() {
        $opts = get_option($this->option_name, array());
        $logs = $this->get_logs();
        $csv_vars = get_option('gemini_csv_columns', array());
        $last_index = get_option('gemini_last_processed_index', 0);
        $csv_path = get_option('gemini_csv_path');
        $total_rows = $csv_path && file_exists($csv_path) ? count(file($csv_path)) - 1 : 0;
        ?>
        <div class="wrap" id="gemini-app">
            <h1 class="text-2xl font-bold mb-5 text-blue-800">Gemini AI Auto Poster v6.0 (Google Gemini API + Proxy)</h1>
            
            <div class="flex border-b border-gray-200 mb-8">
                <button onclick="switchTab('create')" id="tab-create-btn" class="py-3 px-6 border-b-2 border-blue-600 font-bold text-blue-600 uppercase text-xs">Создание статей</button>
                <button onclick="switchTab('settings')" id="tab-settings-btn" class="py-3 px-6 border-b-2 border-transparent font-bold text-gray-400 hover:text-gray-600 uppercase text-xs">Настройки</button>
                <button onclick="switchTab('logs')" id="tab-logs-btn" class="py-3 px-6 border-b-2 border-transparent font-bold text-gray-400 hover:text-gray-600 uppercase text-xs">Логи</button>
            </div>

            <!-- Вкладка 1: Создание статей -->
            <div id="tab-create" class="tab-content">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                    <div class="col-span-1">
                        <div class="bg-white p-6 rounded-xl shadow-sm border border-gray-200 sticky top-5">
                            <h2 class="font-black mb-4 text-center text-gray-700">Статистика CSV</h2>
                            <div class="space-y-3 text-sm">
                                <div class="flex justify-between">
                                    <span class="text-gray-500">Всего строк:</span>
                                    <span class="font-bold"><?php echo $total_rows; ?></span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-500">Обработано:</span>
                                    <span class="font-bold text-blue-600"><?php echo $last_index; ?></span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-500">Осталось:</span>
                                    <span class="font-bold text-green-600"><?php echo max(0, $total_rows - $last_index); ?></span>
                                </div>
                            </div>
                            <hr class="my-6">
                            <button onclick="resetCSV()" class="w-full bg-gray-100 text-gray-700 py-3 rounded-lg text-xs font-bold hover:bg-gray-200 transition uppercase mb-3">
                                🔄 Сбросить CSV
                            </button>
                            <p class="text-[10px] text-gray-400 text-center">Загрузите новый CSV для сброса счетчика</p>
                        </div>
                    </div>
                    
                    <div class="col-span-2 space-y-6">
                        <div class="bg-gradient-to-r from-blue-500 to-blue-600 p-8 rounded-xl shadow-lg text-white">
                            <h2 class="text-xl font-black mb-2 uppercase">Создать статью</h2>
                            <p class="text-blue-100 text-sm mb-6">Нажмите кнопку для создания одного черновика. Интервал 120-180 секунд для качественной генерации.</p>
                            <button onclick="createDraft()" id="create-btn" class="w-full bg-white text-blue-600 py-5 rounded-xl font-black hover:bg-blue-50 transition uppercase text-sm tracking-wider shadow-lg">
                                ✨ Создать черновик
                            </button>
                            <div id="create-status" class="mt-4 hidden">
                                <div class="bg-blue-700 bg-opacity-50 p-4 rounded-lg">
                                    <div class="flex items-center">
                                        <div class="animate-spin rounded-full h-5 w-5 border-b-2 border-white mr-3"></div>
                                        <span class="text-sm">Создание статьи (это займёт около 3-4 минут)...</span>
                                    </div>
                                </div>
                            </div>
                            <div id="create-error" class="mt-4 hidden bg-red-600 bg-opacity-50 p-4 rounded-lg text-sm"></div>
                        </div>
                        
                        <div class="bg-white p-6 rounded-xl shadow-sm border border-gray-200">
                            <h3 class="font-black text-gray-700 mb-4 uppercase text-xs">Как использовать:</h3>
                            <ol class="space-y-2 text-sm text-gray-600 list-decimal list-inside">
                                <li>Загрузите CSV файл</li>
                                <li>Настройте <strong>Google Gemini API Key</strong> во вкладке <strong>"Настройки"</strong></li>
                                <li>Нажмите <strong>"СОХРАНИТЬ ВСЕ НАСТРОЙКИ"</strong></li>
                                <li>Нажмите <strong>"Создать черновик"</strong></li>
                                <li>Подождите <strong>3-4 минуты</strong> (автоматическая задержка 120-180 сек)</li>
                                <li>Повторите для следующей статьи</li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Вкладка 2: Настройки -->
            <div id="tab-settings" class="tab-content hidden">
                <form id="gemini-form">
                    <?php
                    $nonce = wp_create_nonce('gemini_poster_nonce');
                    echo '<input type="hidden" name="nonce" value="' . $nonce . '" />';
                    ?>
                    
                    <div class="grid grid-cols-1 md:grid-cols-4 gap-8">
                        <div class="col-span-1">
                            <div class="bg-white p-5 rounded-xl shadow-sm border border-gray-200 sticky top-5">
                                <h2 class="font-black mb-4 uppercase text-gray-400 text-[10px] tracking-widest text-center">CSV Данные</h2>
                                <input type="file" id="csv_file" accept=".csv" class="hidden" onchange="uploadCSV()">
                                <button type="button" onclick="document.getElementById('csv_file').click()" class="w-full mb-6 bg-blue-600 text-white py-3 rounded-lg text-[11px] font-bold transition uppercase">Обновить CSV</button>
                                
                                <div class="space-y-2 max-h-[500px] overflow-y-auto pr-2 custom-scroll">
                                    <?php if(!empty($csv_vars)): foreach($csv_vars as $v): ?>
                                        <button type="button" onclick="copyVar('[<?php echo esc_attr($v); ?>]')" class="w-full text-left bg-gray-50 border border-gray-100 px-3 py-2 rounded text-[11px] hover:border-blue-300 transition font-mono text-gray-600 overflow-hidden text-ellipsis whitespace-nowrap">
                                            [<?php echo esc_html($v); ?>]
                                        </button>
                                    <?php endforeach; endif; ?>
                                </div>
                            </div>
                        </div>
                        
                        <div class="col-span-3 space-y-8">
                            <div class="bg-white p-8 rounded-xl shadow-sm border border-gray-200">
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                                    <div>
                                        <label class="block text-[10px] font-black text-gray-400 uppercase mb-3">Заголовок H1</label>
                                        <input type="text" name="h1_template" value="<?php echo esc_attr(isset($opts['h1_template']) ? $opts['h1_template'] : '[holiday]'); ?>" class="w-full border-gray-200 p-4 rounded-lg shadow-sm">
                                    </div>
                                    <div>
                                        <label class="block text-[10px] font-black text-gray-400 uppercase mb-3">Slug (URL)</label>
                                        <input type="text" name="slug_template" value="<?php echo esc_attr(isset($opts['slug_template']) ? $opts['slug_template'] : '[slug]'); ?>" class="w-full border-gray-200 p-4 rounded-lg shadow-sm">
                                    </div>
                                </div>
                                <div class="mt-6">
                                    <label class="block text-[10px] font-black text-green-600 uppercase mb-3">🎯 Yoast Focus Keyword</label>
                                    <input type="text" name="focus_keyword_template" value="<?php echo esc_attr(isset($opts['focus_keyword_template']) ? $opts['focus_keyword_template'] : '[main_keyword]'); ?>" class="w-full border-green-200 border-2 p-4 rounded-lg shadow-sm bg-green-50" placeholder="[main_keyword] или [holiday]">
                                    <p class="text-[10px] text-gray-500 mt-2">Используйте переменные из CSV или пишите вручную</p>
                                </div>
                            </div>

                            <div class="bg-white p-8 rounded-xl shadow-sm border border-gray-200">
                                <label class="block text-[10px] font-black text-blue-600 uppercase mb-4">Промпт статьи (TYPE: article)</label>
                                <textarea name="prompt" rows="8" class="w-full border-gray-200 p-5 rounded-xl text-sm bg-gray-50 focus:bg-white transition"><?php echo esc_textarea(isset($opts['prompt']) ? $opts['prompt'] : ''); ?></textarea>
                            </div>
                            
                            <div class="bg-white p-8 rounded-xl shadow-sm border-l-4 border-purple-600">
                                <label class="block text-[10px] font-black text-purple-600 uppercase mb-4">Промпт статьи — ЧАСТЬ 2 (TYPE: article)</label>
                                <textarea name="prompt_part2" rows="6" class="w-full border-gray-200 p-5 rounded-xl text-sm bg-gray-50 focus:bg-white transition" placeholder="Вторая часть промта (разделы: Стихи, Короткие поздравления, FAQ...)"><?php echo esc_textarea(isset($opts['prompt_part2']) ? $opts['prompt_part2'] : ''); ?></textarea>
                                <p class="text-[10px] text-gray-500 mt-2">Этот промт выполнится после первой части. Используйте для разделов: Стихи, SMS-поздравления, FAQ</p>
                            </div>

                            <div class="bg-white p-8 rounded-xl shadow-sm border-l-4 border-blue-600">
                                <h3 class="text-xs font-black text-gray-800 uppercase mb-6">SEO Промпты (Yoast)</h3>
                                <div class="space-y-4">
                                    <textarea name="title_prompt" rows="2" placeholder="Промпт для Title (TYPE: title)" class="w-full border-gray-200 p-4 rounded-lg text-sm bg-white"><?php echo esc_textarea(isset($opts['title_prompt']) ? $opts['title_prompt'] : ''); ?></textarea>
                                    <textarea name="desc_prompt" rows="2" placeholder="Промпт для Description (TYPE: desc)" class="w-full border-gray-200 p-4 rounded-lg text-sm bg-white"><?php echo esc_textarea(isset($opts['desc_prompt']) ? $opts['desc_prompt'] : ''); ?></textarea>
                                </div>
                            </div>

                            <div class="bg-white p-8 rounded-xl shadow-sm border border-gray-200">
                                <h4 class="font-black text-[10px] uppercase text-gray-400 mb-4 border-b pb-4">🔑 Google Gemini API</h4>
                                <div class="space-y-4">
                                    <div>
                                        <label class="block text-[10px] font-black text-gray-500 uppercase mb-2">API Key</label>
                                        <input type="password" name="gemini_api_key" value="<?php echo isset($opts['gemini_api_key']) ? esc_attr($opts['gemini_api_key']) : ''; ?>" class="w-full border-gray-200 p-4 rounded-lg text-[11px] font-mono text-blue-600" placeholder="Вставьте ваш Google Gemini API Key" autocomplete="off">
                                        <p class="text-[10px] text-gray-400 mt-2">Получите ключ на <a href="https://aistudio.google.com/app/apikey" target="_blank" class="text-blue-600 underline">Google AI Studio</a></p>
                                    </div>
                                    <div>
                                        <label class="block text-[10px] font-black text-gray-500 uppercase mb-2">Модель</label>
                                        <select name="gemini_model" class="w-full border-gray-200 p-4 rounded-lg text-[11px] font-mono text-blue-600">
                                            <option value="gemini-2.5-flash-lite" <?php echo (isset($opts['gemini_model']) && $opts['gemini_model'] === 'gemini-2.5-flash-lite') ? 'selected' : ''; ?>>Gemini 2.5 Flash Lite</option>
                                            <option value="gemini-2.5-flash" <?php echo (isset($opts['gemini_model']) && $opts['gemini_model'] === 'gemini-2.5-flash') ? 'selected' : ''; ?>>Gemini 2.5 Flash</option>
                                        </select>
                                        <p class="text-[10px] text-gray-400 mt-2">Рекомендуется: Gemini 2.5 Flash Lite</p>
                                    </div>
                                    <div class="bg-blue-50 p-4 rounded-lg">
                                        <p class="text-[11px] text-blue-800"><strong>Прокси:</strong> HTTP YOUR_PROXY_IP:YOUR_PROXY_PORT (Германия)</p>
                                        <p class="text-[11px] text-blue-600 mt-1"><strong>Бесплатный лимит:</strong> 15 запросов/минуту</p>
                                        <p class="text-[11px] text-blue-600"><strong>Max Tokens:</strong> 8192</p>
                                        <p class="text-[11px] text-blue-600"><strong>Задержка:</strong> 120-180 секунд</p>
                                    </div>
                                </div>
                                
                                <button type="button" id="save-settings-btn" onclick="saveGeminiSettings()" class="w-full mt-8 bg-blue-600 hover:bg-blue-700 text-white font-bold py-5 px-8 rounded-lg shadow-lg transition duration-200 ease-in-out transform hover:scale-[1.02] flex items-center justify-center cursor-pointer">
                                    <span class="btn-text text-base">💾 СОХРАНИТЬ ВСЕ НАСТРОЙКИ</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Вкладка 3: Логи -->
            <div id="tab-logs" class="tab-content hidden">
                <div class="bg-gray-900 text-green-400 p-8 rounded-2xl font-mono text-[11px] h-[700px] overflow-y-auto custom-scroll shadow-2xl">
                    <button onclick="location.reload()" class="mb-4 text-blue-400 hover:text-white uppercase font-bold text-[10px]">🔄 Обновить логи</button>
                    <button onclick="clearLogs()" class="mb-4 ml-4 text-red-400 hover:text-white uppercase font-bold text-[10px]">🗑️ Очистить логи</button>
                    <div><?php echo nl2br(esc_html($logs)); ?></div>
                </div>
            </div>
        </div>

        <script>
        if (typeof geminiData === 'undefined') {
            console.error('geminiData не загружен!');
        }
        
        function switchTab(tab) {
            document.querySelectorAll('.tab-content').forEach(function(el) { el.classList.add('hidden'); });
            document.getElementById('tab-' + tab).classList.remove('hidden');
            document.querySelectorAll('[id$="-btn"]').forEach(function(btn) {
                btn.classList.remove('border-blue-600', 'text-blue-600');
                btn.classList.add('border-transparent', 'text-gray-400');
            });
            var activeBtn = document.getElementById('tab-' + tab + '-btn');
            activeBtn.classList.remove('border-transparent', 'text-gray-400');
            activeBtn.classList.add('border-blue-600', 'text-blue-600');
        }
        
        function copyVar(text) {
            navigator.clipboard.writeText(text);
            showTemporaryMessage('📋 Скопировано: ' + text, 'success');
        }
        
        function showTemporaryMessage(text, type) {
            let msgDiv = document.getElementById('gemini-message');
            if (!msgDiv) {
                msgDiv = document.createElement('div');
                msgDiv.id = 'gemini-message';
                msgDiv.className = 'fixed top-4 right-4 z-50 p-4 rounded-lg shadow-lg text-white font-medium transition-opacity duration-300';
                document.body.appendChild(msgDiv);
            }
            msgDiv.className = 'fixed top-4 right-4 z-50 p-4 rounded-lg shadow-lg text-white font-medium transition-opacity duration-300 ' +
                (type === 'success' ? 'bg-green-600' : 'bg-red-600');
            msgDiv.textContent = text;
            msgDiv.style.opacity = '1';
            msgDiv.style.display = 'block';
            setTimeout(() => {
                msgDiv.style.opacity = '0';
                setTimeout(() => { msgDiv.style.display = 'none'; }, 300);
            }, 3000);
        }
        
        async function uploadCSV() {
            var fileInput = document.getElementById('csv_file');
            if (!fileInput.files[0]) return;
            var formData = new FormData();
            formData.append('action', 'gemini_upload_csv');
            formData.append('nonce', geminiData.nonce);
            formData.append('csv', fileInput.files[0]);
            try {
                await axios.post(geminiData.ajaxurl, formData);
                showTemporaryMessage('✅ CSV загружен!', 'success');
                setTimeout(() => location.reload(), 1000);
            } catch (error) {
                showTemporaryMessage('❌ Ошибка загрузки CSV', 'error');
            }
        }
        
        async function saveGeminiSettings() {
            const btn = document.getElementById('save-settings-btn');
            const btnText = btn.querySelector('.btn-text');
            const originalText = btnText.textContent;
            
            if (typeof axios === 'undefined') {
                showTemporaryMessage('❌ Ошибка: библиотека axios не загружена', 'error');
                return;
            }
            
            btn.disabled = true;
            btn.classList.add('opacity-75', 'cursor-not-allowed');
            btn.classList.remove('hover:bg-blue-700', 'hover:scale-[1.02]');
            btnText.innerHTML = '<span class="animate-spin mr-2">⏳</span>' + geminiData.l10n.saving;
            
            try {
                const formData = new FormData(document.getElementById('gemini-form'));
                formData.append('action', 'gemini_save_settings');
                const response = await axios.post(geminiData.ajaxurl, formData);
                if (response.data.success) {
                    showTemporaryMessage(geminiData.l10n.saved, 'success');
                } else {
                    showTemporaryMessage(geminiData.l10n.error + (response.data.error || 'Неизвестная ошибка'), 'error');
                }
            } catch (error) {
                console.error('Save error:', error);
                showTemporaryMessage(geminiData.l10n.error + error.message, 'error');
            } finally {
                btn.disabled = false;
                btn.classList.remove('opacity-75', 'cursor-not-allowed');
                btn.classList.add('hover:bg-blue-700', 'hover:scale-[1.02]');
                btnText.textContent = originalText;
            }
        }
        
        async function createDraft() {
            var btn = document.getElementById('create-btn');
            var status = document.getElementById('create-status');
            var errorDiv = document.getElementById('create-error');
            
            btn.disabled = true;
            btn.classList.add('opacity-50');
            status.classList.remove('hidden');
            errorDiv.classList.add('hidden');
            
            try {
                var formData = new FormData();
                formData.append('action', 'gemini_create_draft');
                formData.append('nonce', geminiData.nonce);
                var response = await axios.post(geminiData.ajaxurl, formData);
                if (response.data.success) {
                    showTemporaryMessage('✅ Статья создана! ID: ' + response.data.post_id, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    errorDiv.textContent = '❌ Ошибка: ' + (response.data.error || 'Неизвестная ошибка');
                    errorDiv.classList.remove('hidden');
                }
            } catch (error) {
                errorDiv.textContent = '❌ Ошибка соединения: ' + error.message;
                errorDiv.classList.remove('hidden');
            } finally {
                btn.disabled = false;
                btn.classList.remove('opacity-50');
                status.classList.add('hidden');
            }
        }
        
        async function resetCSV() {
            if (!confirm('Загрузить новый CSV файл для сброса счетчика?')) return;
            var fileInput = document.getElementById('csv_file');
            fileInput.click();
        }
        
        async function clearLogs() {
            if (!confirm('⚠️ Вы уверены, что хотите очистить все логи?')) return;
            try {
                var formData = new FormData();
                formData.append('action', 'gemini_clear_logs');
                formData.append('nonce', geminiData.nonce);
                await axios.post(geminiData.ajaxurl, formData);
                showTemporaryMessage('✅ Логи очищены!', 'success');
                setTimeout(() => location.reload(), 1000);
            } catch (error) {
                showTemporaryMessage('❌ Ошибка: ' + error.message, 'error');
            }
        }
        </script>
        <?php
    }

    public function ajax_upload_csv() {
        if (!check_ajax_referer('gemini_poster_nonce', 'nonce', false)) {
            wp_send_json_error(array('error' => 'Ошибка безопасности'));
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('error' => 'Доступ запрещён'));
        }
        if (!isset($_FILES['csv']) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK) {
            wp_send_json_error(array('error' => 'Ошибка загрузки файла'));
        }
        
        try {
            $file = $_FILES['csv']['tmp_name'];
            
            // 🔥 Проверяем кодировку и удаляем BOM
            $file_content = file_get_contents($file);
            $file_content = str_replace("\xEF\xBB\xBF", '', $file_content);
            
            // Временно сохраняем очищенный файл
            $temp_file = $file . '_clean';
            file_put_contents($temp_file, $file_content);
            
            if (($handle = fopen($temp_file, "r")) !== FALSE) {
                // 🔥 Используем новую безопасную функцию с увеличенным лимитом
                $header = $this->fgetcsv_safe($handle, ';');
                
                if (!$header || empty($header)) {
                    fclose($handle);
                    unlink($temp_file);
                    wp_send_json_error(array('error' => 'Неверный формат CSV или пустой заголовок'));
                }
                
                // 🔥 Фильтруем пустые колонки
                $header = array_filter($header, function($v) {
                    return !empty($v) && $v !== '';
                });
                
                if (empty($header)) {
                    fclose($handle);
                    unlink($temp_file);
                    wp_send_json_error(array('error' => 'CSV файл не содержит valid колонок'));
                }
                
                update_option('gemini_csv_columns', array_map('sanitize_text_field', $header));
                
                $upload_dir = wp_upload_dir();
                $dest = $upload_dir['basedir'] . '/gemini_source.csv';
                
                if (!wp_mkdir_p(dirname($dest))) {
                    fclose($handle);
                    unlink($temp_file);
                    wp_send_json_error(array('error' => 'Не удалось создать директорию'));
                }
                
                // 🔥 Перемещаем очищенный файл
                rename($temp_file, $dest);
                
                update_option('gemini_csv_path', $dest);
                update_option('gemini_last_processed_index', 0);
                
                fclose($handle);
                
                $this->log("📁 CSV загружен: " . count($header) . " колонок");
                $this->log("📋 Колонки: " . implode(', ', $header));
                
                wp_send_json_success();
            } else {
                if (file_exists($temp_file)) {
                    unlink($temp_file);
                }
                wp_send_json_error(array('error' => 'Не удалось открыть файл'));
            }
        } catch (Exception $e) {
            $this->log("❌ Ошибка загрузки CSV: " . $e->getMessage());
            wp_send_json_error(array('error' => 'Ошибка обработки CSV: ' . $e->getMessage()));
        }
    }

    public function ajax_save_settings() {
        if (!check_ajax_referer('gemini_poster_nonce', 'nonce', false)) {
            $this->log("❌ Ошибка безопасности: неверный nonce");
            wp_send_json_error(array('error' => 'Ошибка безопасности'));
        }
        if (!current_user_can('manage_options')) {
            $this->log("❌ Доступ запрещён: недостаточно прав");
            wp_send_json_error(array('error' => 'Доступ запрещён'));
        }
        $safe_data = array();
        $fields_to_save = array(
            'h1_template',
            'slug_template',
            'focus_keyword_template',
            'prompt',
            'prompt_part2',
            'title_prompt',
            'desc_prompt',
            'gemini_api_key',
            'gemini_model'
        );
        foreach ($fields_to_save as $field) {
            if (isset($_POST[$field])) {
                if (in_array($field, array('prompt', 'prompt_part2', 'title_prompt', 'desc_prompt'))) {
                    $allowed_tags = array(
                        'h1' => array(), 'h2' => array(), 'h3' => array(),
                        'h4' => array(), 'h5' => array(), 'h6' => array(),
                        'p' => array(), 'br' => array(),
                        'ul' => array(), 'ol' => array(), 'li' => array(),
                        'strong' => array(), 'b' => array(),
                        'em' => array(), 'i' => array(),
                        'a' => array('href' => array(), 'target' => array()),
                        'blockquote' => array(), 'code' => array(),
                    );
                    $safe_data[$field] = wp_kses(wp_unslash($_POST[$field]), $allowed_tags);
                } else {
                    $safe_data[$field] = sanitize_text_field(wp_unslash($_POST[$field]));
                }
            }
        }
        update_option($this->option_name, $safe_data, false);
        $this->log("⚙️ Настройки успешно сохранены");
        wp_send_json_success(array('message' => 'Настройки сохранены'));
    }

    public function ajax_create_draft() {
    if (!check_ajax_referer('gemini_poster_nonce', 'nonce', false)) {
        $this->log("❌ SECURITY: Неверный nonce в create_draft");
        wp_send_json_error(array('error' => 'Ошибка безопасности. Обновите страницу.'));
    }
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('error' => 'Доступ запрещён'));
    }
    
    $opts = get_option($this->option_name);
    $csv_path = get_option('gemini_csv_path');
    
    if (empty($opts['gemini_api_key'])) {
        $this->log("❌ Ошибка: API Key пустой");
        wp_send_json_error(array('error' => 'API Key Google Gemini не задан в настройках!'));
    }
    if (!$csv_path || !file_exists($csv_path)) {
        $this->log("❌ Ошибка: CSV файл не загружен");
        wp_send_json_error(array('error' => 'CSV файл не загружен'));
    }
    
    $last_index = (int)get_option('gemini_last_processed_index', 0);
    $row_data = null;
    
    try {
        if (($handle = fopen($csv_path, "r")) !== FALSE) {
            // 🔥 Читаем заголовок и сразу очищаем ключи от лишних пробелов
            $headers = $this->fgetcsv_safe($handle, ';');
            
            if (!$headers) {
                fclose($handle);
                wp_send_json_error(array('error' => 'Неверный формат CSV'));
            }
            
            $headers = array_map('trim', $headers);
            $current_idx = 0;
            
            while (($data = $this->fgetcsv_safe($handle, ';')) !== FALSE) {
                // 🛡️ ЗАЩИТА ОТ РАЗРЫВОВ: Пропускаем строки-огрызки (как на 15-й строке)
                // Если в строке меньше 2 колонок — это мусор из-за переноса в CSV
                if (count($data) < 2) {
                    continue; 
                }

                if ($current_idx === $last_index) {
                    $row_data = array();
                    foreach ($headers as $i => $key) {
                        // 🔥 ОЧИСТКА: Убираем пробелы и символы переноса из ячеек
                        $val = isset($data[$i]) ? $data[$i] : '';
                        $row_data[$key] = trim($val);
                    }
                    break;
                }
                $current_idx++;
            }
            fclose($handle);
        }
    } catch (Exception $e) {
        $this->log("❌ Ошибка чтения CSV: " . $e->getMessage());
        wp_send_json_error(array('error' => 'Ошибка чтения CSV файла'));
    }
    
    if (!$row_data) {
        $this->log("❌ Все статьи уже созданы или CSV пуст (Индекс: $last_index)");
        wp_send_json_error(array('error' => 'Все статьи уже созданы или CSV пуст.'));
    }
    
    // 🚀 ОЖИВЛЯЕМ ЛОГ: пишем название праздника перед запуском генерации
    $title = isset($row_data['holiday']) ? $row_data['holiday'] : 'Без названия';
    $this->log("🎯 [Gemini] Запуск генерации (Индекс $last_index): $title");

    $post_id = $this->create_draft($row_data, $opts);
    
    if ($post_id) {
        update_option('gemini_last_processed_index', $last_index + 1);
        $this->log("✅ Статья успешно создана. ID: $post_id");
        wp_send_json_success(array('post_id' => $post_id));
    } else {
        $this->log("❌ Не удалось создать статью для индекса: $last_index");
        wp_send_json_error(array('error' => 'Не удалось создать статью. Проверьте логи.'));
    }
}

    public function ajax_reset_csv() {
        if (!check_ajax_referer('gemini_poster_nonce', 'nonce', false)) {
            wp_send_json_error(array('error' => 'Ошибка безопасности'));
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('error' => 'Доступ запрещён'));
        }
        update_option('gemini_last_processed_index', 0);
        $this->log("🔄 Счётчик CSV сброшен");
        wp_send_json_success();
    }

    public function ajax_clear_logs() {
        if (!check_ajax_referer('gemini_poster_nonce', 'nonce', false)) {
            wp_send_json_error(array('error' => 'Ошибка безопасности'));
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('error' => 'Недостаточно прав'));
        }
        if (file_exists($this->log_file)) {
            file_put_contents($this->log_file, '');
            $this->log("🗑️ Логи очищены пользователем");
            wp_send_json_success();
        } else {
            wp_send_json_error(array('error' => 'Файл логов не найден'));
        }
    }

    private function create_draft($data, $opts) {
    // --- ПОДГОТОВКА ДАННЫХ ---
    $h1 = $this->apply_template(isset($opts['h1_template']) ? $opts['h1_template'] : '[holiday]', $data);
    $slug = sanitize_title($this->apply_template(isset($opts['slug_template']) ? $opts['slug_template'] : '[slug]', $data));
    $focus_keyword = $this->apply_template(isset($opts['focus_keyword_template']) ? $opts['focus_keyword_template'] : '[main_keyword]', $data);
    
    // 🚀 ОЖИВЛЯЕМ ЛОГ: Начало процесса
    $this->log("---------------------------------------------------------");
    $this->log("🎯 [Gemini] Старт генерации статьи: $h1");
    $this->log("🎯 Focus Keyword: $focus_keyword");
    
    // --- ГЕНЕРАЦИЯ КОНТЕНТА (ЧАСТЬ 1) ---
    $this->log("📡 Запрос к Gemini: Генерация Части 1...");
    $raw_content_part1 = $this->fetch_from_gemini($data, isset($opts['prompt']) ? $opts['prompt'] : '', 'article_part1', $opts);
    
    if (!$raw_content_part1) {
        $this->log("❌ Ошибка: Не получен контент Части 1. Прерываем процесс.");
        return false;
    }
    
    $this->log("✅ Часть 1 успешно получена: " . strlen($raw_content_part1) . " символов");
    
    // --- ГЕНЕРАЦИЯ КОНТЕНТА (ЧАСТЬ 2) ---
    $raw_content_part2 = '';
    if (!empty($opts['prompt_part2'])) {
        $this->log("⏳ Ожидание 60 секунд перед Частью 2 (защита от лимитов)...");
        sleep(60);
        
        $this->log("📡 Запрос к Gemini: Генерация Части 2...");
        $raw_content_part2 = $this->fetch_from_gemini($data, $opts['prompt_part2'], 'article_part2', $opts);
        
        if (!$raw_content_part2) {
            $this->log("⚠️ Предупреждение: Часть 2 не сгенерирована, используем только Часть 1");
        } else {
            $this->log("✅ Часть 2 успешно получена: " . strlen($raw_content_part2) . " символов");
        }
    }
    
    // Склейка контента
    $raw_content = $raw_content_part1;
    if (!empty($raw_content_part2)) {
        $raw_content .= "\n\n" . $raw_content_part2;
    }
    
    // Очистка и парсинг
    $parsed = $this->parse_and_clean_content($raw_content);
    $content = $parsed['clean_content'];
    $seo_keywords = $parsed['keywords'];
    
    $content .= "\n[su_divider text=\"ВВЕРХ\" style=\"double\" size=\"12\" margin=\"25\"]";
    $this->log("✅ Контент очищен, добавлен шорткод в футер");
    
    // --- SEO ГЕНЕРАЦИЯ (TITLE И DESCRIPTION) ---
    $this->log("⏳ Ожидание 60 секунд перед SEO-генерацией (Title)...");
    sleep(60);
    
    $this->log("📡 Запрос к Gemini: Генерация SEO Title...");
    $seo_title = $this->fetch_from_gemini($data, isset($opts['title_prompt']) ? $opts['title_prompt'] : '', 'title', $opts);
    
    $this->log("⏳ Ожидание 60 секунд перед SEO-генерацией (Description)...");
    sleep(60);
    
    $this->log("📡 Запрос к Gemini: Генерация SEO Description...");
    $seo_desc = $this->fetch_from_gemini($data, isset($opts['desc_prompt']) ? $opts['desc_prompt'] : '', 'desc', $opts);
    
    // --- СОЗДАНИЕ ПОСТА В WORDPRESS ---
    $this->log("📝 Создание черновика в базе данных...");
    $post_id = wp_insert_post(array(
        'post_title'    => $h1,
        'post_content'  => $content,
        'post_status'   => 'draft',
        'post_name'     => $slug,
        'post_category' => $this->get_existing_categories_path(
            isset($data['Parent_Category']) ? $data['Parent_Category'] : '',
            isset($data['Month_Category']) ? $data['Month_Category'] : '',
            isset($data['Day_Category']) ? $data['Day_Category'] : ''
        )
    ));
    
    if ($post_id) {
        // Установка мета-данных Yoast SEO
        $final_keyword = !empty($focus_keyword) ? $focus_keyword : (isset($seo_keywords) ? $seo_keywords : (isset($data['main_keyword']) ? $data['main_keyword'] : ''));
        
        update_post_meta($post_id, '_yoast_wpseo_focuskw', $final_keyword);
        update_post_meta($post_id, '_yoast_wpseo_title', $seo_title ? $seo_title : $h1);
        update_post_meta($post_id, '_yoast_wpseo_metadesc', $seo_desc ? $seo_desc : '');
        
        $correct_url = home_url('/' . $slug . '/');
        update_post_meta($post_id, '_yoast_wpseo_canonical', $correct_url);
        
        // 🔥 ФИНАЛЬНЫЙ ЛОГ УСПЕХА
        $this->log("✅ УСПЕХ: Статья создана (ID $post_id)");
        $this->log("📊 Итоги: Карточек SEO: " . count($seo_keywords) . " | Символов: " . strlen($content));
        $this->log("---------------------------------------------------------");
        
        return $post_id;
    }
    
    $this->log("❌ КРИТИЧЕСКАЯ ОШИБКА: wp_insert_post не вернул ID статьи.");
    return false;
}

    private function clean_content_from_tags($content) {
        $content = str_replace("\r\n", "\n", $content);
        $content = str_replace("\r", "\n", $content);

        $pattern = '/^[^:\n]*(ALT|TITLE|DESC)[^:\n]*:\s*/miu';
        $content = preg_replace($pattern, '', $content);

        $content = preg_replace('/\n{3,}/', "\n", $content);

        if (strpos($content, 'Стихи') !== false) {
    $content = preg_replace_callback('/(Стихи.*?)(?=Короткие поздравления|FAQ|\Z)/ius', function($matches) {
        return preg_replace('/\n{2,}/', "\n", $matches[1]); // ✅ Работаем со строкой $matches[1]
    }, $content);
}

        return trim($content);
    }

    private function fetch_from_gemini($csv_row, $prompt_template, $type, $opts) {
    // --- ЧАСТЬ 1: ПОДГОТОВКА ЗАПРОСА ---
    $api_key = isset($opts['gemini_api_key']) ? $opts['gemini_api_key'] : '';
    $model = isset($opts['gemini_model']) ? $opts['gemini_model'] : 'gemini-1.5-flash';
    
    if (empty($api_key)) {
        $this->log("❌ Gemini: API Key пустой");
        return "";
    }
    
    $prompt = $this->apply_template($prompt_template, $csv_row);
    $this->log("📤 Gemini запрос ($type): " . strlen($prompt) . " символов");
    
    // Логируем начало промта для отладки
    $this->log("📝 Начало промта: " . substr($prompt, 0, 500));
    
    $url = "https://generativelanguage.googleapis.com/v1/models/{$model}:generateContent?key={$api_key}";
    
    $payload = array(
            'contents' => array(
                array(
                    'parts' => array(
                        array('text' => $prompt)
                    )
                )
            ),
            'generationConfig' => array(
                'temperature' => 1.0,           // Подняли с 0.8 до 1.0 для моделей 2.5 [1]
                'maxOutputTokens' => 65536,     // Увеличили до максимума модели [1, 2]
                'topP' => 0.95,
                'topK' => 64,                   // Подняли с 40 до 64 [1, 3]
                // Добавляем поддержку мышления, если нужно как в Python-тесте:
            ),
            'safetySettings' => array(
                // Ваши настройки BLOCK_NONE остаются без изменений
                array('category' => 'HARM_CATEGORY_HARASSMENT', 'threshold' => 'BLOCK_NONE'),
                array('category' => 'HARM_CATEGORY_HATE_SPEECH', 'threshold' => 'BLOCK_NONE'),
                array('category' => 'HARM_CATEGORY_SEXUALLY_EXPLICIT', 'threshold' => 'BLOCK_NONE'),
                array('category' => 'HARM_CATEGORY_DANGEROUS_CONTENT', 'threshold' => 'BLOCK_NONE')
            )
        );
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
    curl_setopt($ch, CURLOPT_TIMEOUT, 300); // ⚡ Таймаут 5 минут для тяжелых статей
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_ENCODING, ''); // 🔥 Включает автоматическую распадку gzip/deflate
    
   // Настройки прокси
 if (!empty($this->proxy_host)) {
    // Указываем только IP или Хост
    curl_setopt($ch, CURLOPT_PROXY, $this->proxy_host); 
    // Порт указываем отдельной опцией
    curl_setopt($ch, CURLOPT_PROXYPORT, $this->proxy_port); 
    // Данные авторизации
    curl_setopt($ch, CURLOPT_PROXYUSERPWD, "YOUR_PROXY_USER:YOUR_PROXY_PASSWORD");
    // Явно задаем тип HTTP (так как Gost на 3128 ждет именно HTTP запрос)
    curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_HTTP);
    
    // Дополнительно: разрешаем использовать туннель для HTTPS запросов (важно для Google API)
    curl_setopt($ch, CURLOPT_HTTPPROXYTUNNEL, 1);
 }

    // --- ЧАСТЬ 2: ВЫПОЛНЕНИЕ И ОЖИВЛЕНИЕ ЛОГА ---
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    // 🔥 ОЖИВЛЯЕМ ЛОГ: Фиксируем статус ответа от Google
    $this->log("📡 Статус API Gemini: $http_code");

    if ($error) {
        $this->log("❌ Gemini cURL Error: " . $error);
        return "";
    }
    
    // Специальная обработка ошибки лимитов (429)
    if ($http_code === 429) {
        $this->log("⚠️ [Gemini] ОШИБКА 429 (Rate Limit): Превышены бесплатные лимиты Google. Подождите 1-2 минуты.");
    }
    
    if ($http_code !== 200) {
        $this->log("❌ Gemini HTTP $http_code Error: " . substr($response, 0, 500));
        return "";
    }
    
    $res_data = json_decode($response, true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        $this->log("❌ Gemini JSON Error: " . json_last_error_msg());
        return "";
    }
    
    // Проверка наличия текста в ответе
    if (!isset($res_data['candidates'][0]['content']['parts'][0]['text'])) {
        $this->log("❌ Gemini: Нет текста в ответе!");
        $this->log("⚠️ Полный ответ API: " . json_encode($res_data, JSON_UNESCAPED_UNICODE));
        
        if (isset($res_data['promptFeedback']['blockReason'])) {
            $this->log("🚫 Gemini заблокировал запрос (Feedback): " . $res_data['promptFeedback']['blockReason']);
        }
        return "";
    }
    
    $content = trim($res_data['candidates'][0]['content']['parts'][0]['text']);
    $this->log("✅ Gemini: получено " . strlen($content) . " символов");
    
    // Логирование причин завершения
    if (isset($res_data['candidates']['finishReason'])) {
        $reason = $res_data['candidates']['finishReason'];
        $this->log("🏁 Причина завершения (finishReason): " . $reason);
        
        if ($reason === 'MAX_TOKENS') {
            $this->log("⚠️ ВНИМАНИЕ: Текст мог быть обрезан (превышен лимит токенов)!");
        } elseif ($reason === 'SAFETY') {
            $this->log("🚫 ОШИБКА: Контент заблокирован цензурой Google!");
        } elseif ($reason === 'RECITATION') {
            $this->log("⚠️ ВНИМАНИЕ: Обнаружено прямое цитирование (копирайт)!");
        }
    }
    
    // Проверка на мусорные данные (Array)
    if (stripos($content, 'Array') !== false) {
        $this->log("⚠️ ОБНАРУЖЕНО 'Array' в тексте! Проверьте шаблоны.");
        $pos = stripos($content, 'Array');
        $this->log("📝 Контекст мусора: " . substr($content, max(0, $pos - 50), 150));
    }
    
    // Проверка структуры (наличие стихов)
    if (stripos($content, '<h2>Стихи</h2>') === false && stripos($content, 'Стихи') === false) {
        $this->log("❌ ПРЕДУПРЕЖДЕНИЕ: Раздел 'Стихи' не найден в ответе.");
        $this->log("📝 Конец статьи: " . substr($content, -500));
    }
    
    return $content;
}

    private function parse_and_clean_content($raw_content) {
        $keywords = array();
        $clean_content = $raw_content;
        
        if (preg_match_all('/### КЛЮЧЕВОЕ СЛОВО:\s*(.+)/i', $raw_content, $matches)) {
            $keywords = $matches[1];
            $clean_content = preg_replace('/### КЛЮЧЕВОЕ СЛОВО:\s*.+/i', '', $raw_content);
        }
        
        $clean_content = $this->clean_content_from_tags($clean_content);
        
        return array('clean_content' => $clean_content, 'keywords' => $keywords);
    }

    private function apply_template($template, $data) {
        foreach($data as $k => $v) {
            if (is_array($v)) {
                $this->log("⚠️ WARNING: Переменная [$k] содержит массив!");
                $v = '';
            }
            
            if (!is_string($v)) {
                $v = strval($v);
            }
            
            $template = str_replace("[$k]", $v, $template);
        }
        return $template;
    }

    private function get_existing_categories_path($p, $m, $d) {
        $ids = array();
        foreach(array($p, $m, $d) as $name) {
            if($name) {
                $term = get_term_by('name', $name, 'category');
                if($term) $ids[] = $term->term_id;
            }
        }
        return !empty($ids) ? $ids : array(1);
    }

   private function log($msg) {
    // Если передали массив или объект, превращаем в строку
    if (is_array($msg) || is_object($msg)) {
        $msg = print_r($msg, true);
    }

    // 🔥 FIX: Приводим к строке и убираем недопустимые символы
    if (!is_string($msg)) {
        $msg = (string) $msg;
    }
    
    // Удаляем бинарный мусор и нечитаемые символы, оставляем только валидный UTF-8
    $msg = preg_replace('/[^\x{0009}\x{000a}\x{000d}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $msg);

    $log_dir = dirname($this->log_file);
    if (!file_exists($log_dir)) {
        wp_mkdir_p($log_dir);
    }
    
    if (!is_writable($log_dir)) {
        error_log("Gemini Poster: Директория $log_dir недоступна для записи!");
        return;
    }

    // Форматируем запись
    $entry = "[" . date('Y-m-d H:i:s') . "] " . $msg . "\n";
    
    // Пишем в файл
    $result = file_put_contents($this->log_file, $entry, FILE_APPEND | LOCK_EX);
    if ($result === false) {
        error_log("Gemini Poster: Не удалось записать в лог файл " . $this->log_file);
    }
}

    private function get_logs() {
        if (!file_exists($this->log_file)) {
            return "📁 Лог файл не создан.\n\n" . 
                   "🔍 Путь: " . $this->log_file . "\n" .
                   "✅ Попробуйте создать статью - лог появится после первого запроса.";
        }
        
        if (!is_readable($this->log_file)) {
            return "❌ Лог файл недоступен для чтения!\nПуть: " . $this->log_file;
        }
        
        $lines = file($this->log_file);
        
        if (empty($lines)) {
            return "📝 Логи пусты (файл существует но пустой).";
        }
        
        return implode("", array_slice($lines, -100));
    }

    public function add_image_meta_box() {
        add_meta_box(
            'gemini_image_meta_processor',
            '🖼️ Авто ALT и TITLE',
            array($this, 'render_image_meta_box'),
            'post',
            'side',
            'high'
        );
    }

    public function render_image_meta_box($post) {
        if ($post->post_status === 'auto-draft') {
            echo '<p class="text-gray-500 text-sm">Сначала сохраните черновик</p>';
            return;
        }
        ?>
        <div class="gemini-image-meta-box">
            <p class="description" style="margin-bottom: 15px; font-size: 12px; line-height: 1.6;">
                <strong>Автоматическая обработка:</strong><br><br>
                1️⃣ Первая строка под картинкой → <strong>ALT</strong> (удалится)<br>
                2️⃣ Вторая строка → <strong>TITLE</strong> (останется)<br>
                3️⃣ Третья и далее → без изменений
            </p>
            <button type="button" id="gemini-process-images-btn" class="button button-primary button-large" style="width: 100%; margin-bottom: 10px;">
                ⚡ Обработать все изображения
            </button>
            <div id="gemini-process-result" style="margin-top: 10px;"></div>
        </div>
        
        <script>
        jQuery(document).ready(function($) {
            $('#gemini-process-images-btn').on('click', function(e) {
                e.preventDefault();
                
                if (!confirm('⚠️ Обработка всех изображений в статье!\n\n• 1-я строка под каждой картинкой → ALT (удалится)\n• 2-я строка → TITLE (останется)\n\nПродолжить?')) {
                    return;
                }
                
                var $btn = $(this);
                var $result = $('#gemini-process-result');
                var postId = <?php echo $post->ID; ?>;
                
                $btn.prop('disabled', true).html('<span class="spinner is-active" style="float: none; margin: 0 5px 0 0;"></span> Обработка...');
                $result.html('');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'process_image_attributes',
                        post_id: postId,
                        nonce: '<?php echo wp_create_nonce('gemini_image_meta'); ?>'
                    },
                    success: function(response) {
                        if (response.success) {
                            var data = response.data;
                            var msg = '<div class="notice notice-success" style="margin: 10px 0 0 0; padding: 8px;">';
                            msg += '<p><strong>✅ Готово!</strong></p>';
                            msg += '<p>Обработано: <strong>' + data.count + '</strong> изображений</p>';
                            if (data.processed && data.processed.length > 0) {
                                msg += '<details style="margin-top: 8px; font-size: 11px;"><summary style="cursor: pointer; color: #2271b1;">Показать детали</summary><ul style="margin: 8px 0; padding-left: 20px;">';
                                $.each(data.processed, function(i, item) {
                                    msg += '<li style="margin: 4px 0; border-bottom: 1px solid #f0f0f1; padding-bottom: 4px;">';
                                    msg += '<strong>ALT:</strong> ' + item.alt + '<br>';
                                    msg += '<strong>TITLE:</strong> ' + item.title;
                                    msg += '</li>';
                                });
                                msg += '</ul></details>';
                            }
                            msg += '</div>';
                            $result.html(msg);
                            
                            setTimeout(function() {
                                location.reload();
                            }, 2500);
                        } else {
                            $result.html('<div class="notice notice-error" style="margin: 10px 0 0 0; padding: 8px;"><p>❌ Ошибка: ' + (response.data.error || 'Неизвестная ошибка') + '</p></div>');
                            $btn.prop('disabled', false).text('⚡ Обработать изображения');
                        }
                    },
                    error: function(xhr, status, error) {
                        $result.html('<div class="notice notice-error" style="margin: 10px 0 0 0; padding: 8px;"><p>❌ Ошибка: ' + error + '</p></div>');
                        $btn.prop('disabled', false).text('⚡ Обработать изображения');
                    }
                });
            });
        });
        </script>
        <?php
    }

    public function ajax_process_image_attributes() {
        if (!check_ajax_referer('gemini_image_meta', 'nonce', false)) {
            wp_send_json_error(array('error' => 'Ошибка безопасности'));
        }
        
        if (!current_user_can('edit_post', $_POST['post_id'])) {
            wp_send_json_error(array('error' => 'Нет прав'));
        }
        
        $post_id = intval($_POST['post_id']);
        $post = get_post($post_id);
        
        wp_save_post_revision($post_id);
        
        $content = $post->post_content;
        $count = 0;
        $skipped = 0;
        $processed = array();
        
        $lines = explode("\n", $content);
        $newLines = array();
        $i = 0;
        
        while ($i < count($lines)) {
            $currentLine = $lines[$i];
            
            if (preg_match('/<img([^>]*)>/i', $currentLine, $imgMatch)) {
                $fullImgTag = $imgMatch[0];
                $imgAttrs = $imgMatch[1];
                
                if (preg_match('/alt=["\']([^"\']+)["\']/i', $imgAttrs, $existingAlt)) {
                    if (!empty(trim($existingAlt[1]))) {
                        $newLines[] = $currentLine;
                        $skipped++;
                        $i++;
                        continue;
                    }
                }
                
                $textLines = array();
                $indicesToRemove = array();
                
                for ($j = $i + 1; $j < count($lines) && count($textLines) < 2; $j++) {
                    $trimmedLine = trim($lines[$j]);
                    if (!empty($trimmedLine)) {
                        $textLines[] = $trimmedLine;
                        $indicesToRemove[] = $j;
                    }
                }
                
                $altText = isset($textLines[0]) ? trim($textLines[0]) : '';
                $titleText = isset($textLines[1]) ? trim($textLines[1]) : '';
                
                preg_match_all('/(\w+)=(["\'])(.*?)\2/', $imgAttrs, $attrMatches, PREG_SET_ORDER);
                
                $attrs = array();
                foreach ($attrMatches as $attrMatch) {
                    $attrName = strtolower($attrMatch[1]);
                    $attrValue = $attrMatch[3];
                    $attrs[$attrName] = $attrValue;
                }
                
                if (!empty($altText)) {
                    $attrs['alt'] = esc_attr($altText);
                }
                
                if (!empty($titleText) && !isset($attrs['title'])) {
                    $attrs['title'] = esc_attr($titleText);
                }
                
                $newImgTag = '<img';
                foreach ($attrs as $key => $value) {
                    $newImgTag .= ' ' . $key . '="' . $value . '"';
                }
                $newImgTag .= ' />';
                
                $newLines[] = str_replace($fullImgTag, $newImgTag, $currentLine);
                
                for ($k = $i + 1; $k < count($lines); $k++) {
                    if (isset($indicesToRemove[0]) && $k === $indicesToRemove[0]) {
                        continue;
                    }
                    
                    $newLines[] = $lines[$k];
                    
                    if (isset($indicesToRemove[1]) && $k === $indicesToRemove[1]) {
                        $i = $k;
                        break;
                    }
                }
                
                if (!empty($altText) || !empty($titleText)) {
                    $count++;
                    $processed[] = array(
                        'alt' => esc_html($altText),
                        'title' => esc_html($titleText)
                    );
                }
            } else {
                $newLines[] = $currentLine;
            }
            
            $i++;
        }
        
        $newContent = implode("\n", $newLines);
        
        remove_filter('content_save_pre', 'wp_filter_post_kses');
        remove_filter('content_filtered_save_pre', 'wp_filter_post_kses');
        
        wp_update_post(array(
            'ID' => $post_id,
            'post_content' => $newContent
        ));
        
        add_filter('content_save_pre', 'wp_filter_post_kses');
        add_filter('content_filtered_save_pre', 'wp_filter_post_kses');
        
        $this->log("🖼️ Авто ALT/TITLE: обработано $count, пропущено $skipped");
        
        wp_send_json_success(array(
            'count' => $count,
            'skipped' => $skipped,
            'processed' => $processed
        ));
    }
}

new GeminiAIPoster();