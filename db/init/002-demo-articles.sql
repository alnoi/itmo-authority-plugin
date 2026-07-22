USE `mediawiki`;

SET @seed_ts := '20260722120000';
SET @had_demo_article := (
  SELECT COUNT(*)
  FROM `page`
  WHERE `page_id` = 9
     OR ( `page_namespace` = 0 AND `page_title` IN ( 'DiscreteMath/Counting', 'DiscreteMath/CombinatorialObjects' ) )
);

DELETE FROM `pagelinks`
WHERE `pl_from` = 9
   OR ( `pl_from` IN ( 1, 5 ) AND `pl_title` IN ( 'DiscreteMath/Counting', 'DiscreteMath/CombinatorialObjects' ) );

DELETE FROM `recentchanges` WHERE `rc_id` IN ( 41, 42, 43 );
DELETE FROM `revision` WHERE `rev_id` IN ( 23, 24, 25 );
DELETE FROM `text` WHERE `old_id` IN ( 23, 24, 25 );
DELETE FROM `page`
WHERE `page_id` = 9
   OR ( `page_namespace` = 0 AND `page_title` IN ( 'DiscreteMath/Counting', 'DiscreteMath/CombinatorialObjects' ) );

SET @main_text := '= ITMO Wiki Auth PoC =

Это демо-вики для проверки авторизации через Mock MyITMO и ролевой модели учебных вики-конспектов.

== Быстрые ссылки ==
* [[DiscreteMath/Intro|Дискретная математика: введение]]
* [[DiscreteMath/GraphTheory|Дискретная математика: теория графов]]
* [[DiscreteMath/CombinatorialObjects|Дискретная математика: комбинаторные объекты]]
* [[Служебная:UniversityLogin|Вход через MyITMO]]
* [[Служебная:UniversitySuggestions|Предложенные правки]]
* [[Служебная:UniversityRoles|Управление ролями]]

== Как устроены права ==
* Гость читает страницы и может предложить правку.
* Ученик входит через MyITMO и предлагает правки от своего имени.
* Учитель управляет своей секцией и утверждает предложения.
* Редактор редактирует страницы назначенной секции.
* Общий администратор управляет всеми ролями.

== Что показать преподавателю ==
Откройте статью [[DiscreteMath/CombinatorialObjects|Комбинаторные объекты]]: это сокращенная демо-версия реального конспекта NEERC wiki с формулами, таблицей и ссылкой на источник.';

SET @intro_text := '= Дискретная математика =

Эта секция используется как демо-предмет для проверки ролевой модели.

== Темы ==
* [[DiscreteMath/GraphTheory|Теория графов]]
* [[DiscreteMath/CombinatorialObjects|Комбинаторные объекты]]

== Как добавлять материалы ==
Учитель или редактор секции <code>DiscreteMath</code> может создать новую страницу с префиксом <code>DiscreteMath/</code>.

Обычный ученик может предложить правку через страницу [[Служебная:UniversitySuggestions|Предложенные правки]]. После утверждения учителем правка попадет в целевую страницу.

== Demo-flow ==
Для демонстрации можно войти как <code>AndreyTeacherCandidate</code>, открыть страницу [[DiscreteMath/CombinatorialObjects|Комбинаторные объекты]] и попробовать отредактировать ее. Затем можно войти как <code>PetrStudent</code> и отправить предложение правки через специальную страницу.';

SET @article_text := '= Комбинаторные объекты =

Эта демо-страница подготовлена по материалам статьи [https://neerc.ifmo.ru/wiki/index.php?title=%D0%9A%D0%BE%D0%BC%D0%B1%D0%B8%D0%BD%D0%B0%D1%82%D0%BE%D1%80%D0%BD%D1%8B%D0%B5_%D0%BE%D0%B1%D1%8A%D0%B5%D0%BA%D1%82%D1%8B NEERC wiki: Комбинаторные объекты]. Текст сокращен и адаптирован для локального показа плагина авторизации.

== Идея ==
Комбинаторный объект - это конечная структура, которую нужно посчитать, выбрать, упорядочить или построить при заданных ограничениях. В задачах обычно важно, различаются ли элементы, разрешены ли повторения и считается ли порядок существенным.

Если порядок элементов важен, объект рассматривают как упорядоченный. Если порядок не важен, один и тот же набор элементов не должен считаться несколько раз.

== Основные виды ==
{| class="wikitable"
! Вид объекта !! Что считается !! Число объектов
|-
| Битовые векторы длины <code>n</code> || Последовательности из нулей и единиц || <code>2^n</code>
|-
| Перестановки || Все порядки <code>n</code> различных элементов || <code>n!</code>
|-
| Размещения из <code>n</code> по <code>k</code> || Упорядоченный выбор <code>k</code> различных элементов || <code>n! / (n - k)!</code>
|-
| Размещения с повторениями || Упорядоченный выбор <code>k</code> элементов, повторы разрешены || <code>n^k</code>
|-
| Сочетания из <code>n</code> по <code>k</code> || Неупорядоченный выбор <code>k</code> различных элементов || <code>n! / (k! * (n - k)!)</code>
|-
| Сочетания с повторениями || Неупорядоченный выбор <code>k</code> элементов с повторами || <code>(n + k - 1)! / (k! * (n - 1)!)</code>
|}

== Примеры ==
* Битовый вектор длины <code>n</code> можно представить как результат <code>n</code> независимых выборов между 0 и 1.
* Перестановка описывает порядок всех элементов, например рассадку <code>n</code> человек по <code>n</code> местам.
* Размещение отвечает на вопрос, сколько способов выбрать <code>k</code> мест или ролей из <code>n</code>, когда порядок выбора важен.
* Сочетание используется, когда важен только набор выбранных элементов, например команда из <code>k</code> человек.

== Почему формулы отличаются ==
Для размещений порядок сохраняется: выбранные элементы можно переставлять и получать новые варианты. Для сочетаний порядок игнорируется, поэтому число размещений делят на <code>k!</code> - количество перестановок внутри выбранного набора.

Сочетания с повторениями удобно считать через векторы из единиц и разделителей: <code>k</code> единиц обозначают выбранные элементы, а <code>n - 1</code> разделителей разбивают их по типам. Поэтому остается выбрать позиции для единиц среди <code>n + k - 1</code> позиций.

== Мини-задачи для проверки ==
# Сколько битовых строк длины 8 существует?
# Сколькими способами можно выбрать старосту и заместителя из группы из 20 студентов?
# Сколькими способами можно выбрать 3 книги из 10, если порядок выбора не важен?
# Чем отличается ответ в предыдущей задаче, если одну и ту же книгу можно выбрать несколько раз?

== Связанные страницы ==
* [[DiscreteMath/Intro|Дискретная математика: введение]]
* [[DiscreteMath/GraphTheory|Теория графов]]
* [https://neerc.ifmo.ru/wiki/index.php?title=%D0%9A%D0%BE%D0%BC%D0%B1%D0%B8%D0%BD%D0%B0%D1%82%D0%BE%D1%80%D0%BD%D1%8B%D0%B5_%D0%BE%D0%B1%D1%8A%D0%B5%D0%BA%D1%82%D1%8B Оригинальная статья NEERC wiki]';

INSERT INTO `text` (`old_id`, `old_text`, `old_flags`) VALUES
  (23, @intro_text, 'utf-8'),
  (24, @article_text, 'utf-8'),
  (25, @main_text, 'utf-8');

INSERT INTO `page` (`page_id`, `page_namespace`, `page_title`, `page_restrictions`, `page_is_redirect`, `page_is_new`, `page_random`, `page_touched`, `page_links_updated`, `page_latest`, `page_len`, `page_content_model`, `page_lang`) VALUES
  (9, 0, 'DiscreteMath/CombinatorialObjects', '', 0, 1, 0.314159265359, @seed_ts, @seed_ts, 24, LENGTH(@article_text), 'wikitext', NULL);

UPDATE `page`
SET `page_touched` = @seed_ts,
    `page_links_updated` = @seed_ts,
    `page_latest` = 23,
    `page_len` = LENGTH(@intro_text)
WHERE `page_id` = 5;

UPDATE `page`
SET `page_touched` = @seed_ts,
    `page_links_updated` = @seed_ts,
    `page_latest` = 25,
    `page_len` = LENGTH(@main_text)
WHERE `page_id` = 1;

INSERT INTO `revision` (`rev_id`, `rev_page`, `rev_text_id`, `rev_comment`, `rev_user`, `rev_user_text`, `rev_timestamp`, `rev_minor_edit`, `rev_deleted`, `rev_len`, `rev_parent_id`, `rev_sha1`, `rev_content_model`, `rev_content_format`) VALUES
  (23, 5, 23, 'Seed: add link to NEERC combinatorial objects demo article', 7, 'AndreyTeacherCandidate', @seed_ts, 0, 0, LENGTH(@intro_text), 16, 'seedintrocomboobjects000001', NULL, NULL),
  (24, 9, 24, 'Seed: create NEERC-based combinatorial objects demo article', 7, 'AndreyTeacherCandidate', @seed_ts, 0, 0, LENGTH(@article_text), 0, 'seedcomboobjectsarticle0001', NULL, NULL),
  (25, 1, 25, 'Seed: link NEERC combinatorial objects demo article from main page', 6, 'ItmoAdmin', @seed_ts, 0, 0, LENGTH(@main_text), 15, 'seedmaincomboobjects000001', NULL, NULL);

INSERT INTO `pagelinks` (`pl_from`, `pl_from_namespace`, `pl_namespace`, `pl_title`) VALUES
  (1, 0, 0, 'DiscreteMath/CombinatorialObjects'),
  (5, 0, 0, 'DiscreteMath/CombinatorialObjects'),
  (9, 0, 0, 'DiscreteMath/GraphTheory'),
  (9, 0, 0, 'DiscreteMath/Intro');

INSERT INTO `recentchanges` (`rc_id`, `rc_timestamp`, `rc_user`, `rc_user_text`, `rc_namespace`, `rc_title`, `rc_comment`, `rc_comment_id`, `rc_minor`, `rc_bot`, `rc_new`, `rc_cur_id`, `rc_this_oldid`, `rc_last_oldid`, `rc_type`, `rc_source`, `rc_patrolled`, `rc_ip`, `rc_old_len`, `rc_new_len`, `rc_deleted`, `rc_logid`, `rc_log_type`, `rc_log_action`, `rc_params`) VALUES
  (41, @seed_ts, 7, 'AndreyTeacherCandidate', 0, 'DiscreteMath/Intro', 'Seed: add link to NEERC combinatorial objects demo article', 0, 0, 0, 0, 5, 23, 16, 0, 'mw.edit', 1, '', 783, LENGTH(@intro_text), 0, 0, NULL, '', ''),
  (42, @seed_ts, 7, 'AndreyTeacherCandidate', 0, 'DiscreteMath/CombinatorialObjects', 'Seed: create NEERC-based combinatorial objects demo article', 0, 0, 0, 1, 9, 24, 0, 1, 'mw.new', 1, '', NULL, LENGTH(@article_text), 0, 0, NULL, NULL, NULL),
  (43, @seed_ts, 6, 'ItmoAdmin', 0, 'Заглавная_страница', 'Seed: link NEERC combinatorial objects demo article from main page', 0, 0, 0, 0, 1, 25, 15, 0, 'mw.edit', 1, '', 1180, LENGTH(@main_text), 0, 0, NULL, '', '');

UPDATE `site_stats`
SET `ss_total_edits` = `ss_total_edits` + IF( @had_demo_article = 0, 3, 0 ),
    `ss_good_articles` = `ss_good_articles` + IF( @had_demo_article = 0, 1, 0 ),
    `ss_total_pages` = `ss_total_pages` + IF( @had_demo_article = 0, 1, 0 )
WHERE `ss_row_id` = 1;

ALTER TABLE `page` AUTO_INCREMENT = 10;
ALTER TABLE `revision` AUTO_INCREMENT = 26;
ALTER TABLE `text` AUTO_INCREMENT = 26;
ALTER TABLE `recentchanges` AUTO_INCREMENT = 44;
