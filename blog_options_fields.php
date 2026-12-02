<fieldset>
  <legend>Language</legend>
  <div class="blog-language-choices">
    <label><input type="radio" name="language" value="hindi" required><span>हिंदी</span></label>
    <label><input type="radio" name="language" value="english" checked><span>English</span></label>
    <label><input type="radio" name="language" value="hinglish"><span>Hinglish 50/50</span></label>
  </div>
  <p data-blog-hinglish-help class="blog-options-hint">English headings. The body targets a 50/50 Hindi and English word mix, balanced across paragraphs.</p>
</fieldset>
<fieldset>
  <legend>Article word count</legend>
  <input class="text-input blog-word-count" type="number" name="words" aria-label="Article word count" min="100" max="10000" step="1" value="1000" required>
  <div class="blog-word-presets">
    <?php foreach ([500, 800, 1000, 1500, 2000, 3000, 5000] as $words): ?>
      <button type="button" class="btn-ghost" data-blog-words="<?= $words ?>"><?= $words ?></button>
    <?php endforeach; ?>
  </div>
  <p class="blog-options-hint">100–10,000 words, excluding headings and FAQs.</p>
</fieldset>
