<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="3.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:xlink="http://www.w3.org/1999/xlink"
    xmlns:fj="http://format-jats.local/ns"
    exclude-result-prefixes="fj xlink">

    <xsl:template match="front">
        <header class="front">
            <!-- Inject dynamic PDF metadata block -->
            <xsl:call-template name="pdf-calculated-vars" />

            <!-- Cabecera Gris -->
            <xsl:variable name="issue-year" select="(
                article-meta/pub-date[@date-type='collection' or @pub-type='collection']/year,
                article-meta/pub-date[@date-type='pub' or @pub-type='epub']/year,
                article-meta/pub-date/year
            )[1]" />
            <div class="analesps-header">
                <!-- Columna Izquierda -->
                <div class="header-left">
                    <img src="./logo.png" alt="Journal Logo"
                        class="journal-logo" />
                    <div class="journal-info">
                        <p class="journal-info-title">
                            <xsl:variable name="journal-title-es" select="normalize-space((
                                journal-meta/journal-title-group/journal-title[@xml:lang='es'],
                                journal-meta/journal-title-group/trans-title-group[@xml:lang='es']/trans-title
                            )[1])" />
                            <xsl:variable name="journal-title-en" select="normalize-space((
                                journal-meta/journal-title-group/journal-title[@xml:lang='en'],
                                journal-meta/journal-title-group/trans-title-group[@xml:lang='en']/trans-title
                            )[1])" />
                            <xsl:variable name="journal-title-fallback" select="normalize-space(journal-meta/journal-title-group/journal-title[1])" />
                            <xsl:choose>
                                <xsl:when test="$journal-title-es != '' and $journal-title-en != '' and lower-case($journal-title-es) != lower-case($journal-title-en)">
                                    <xsl:value-of select="lower-case($journal-title-es)" />
                                    <xsl:text> [</xsl:text>
                                    <xsl:value-of select="lower-case($journal-title-en)" />
                                    <xsl:text>]</xsl:text>
                                </xsl:when>
                                <xsl:when test="$journal-title-es != ''">
                                    <xsl:value-of select="lower-case($journal-title-es)" />
                                </xsl:when>
                                <xsl:when test="$journal-title-en != ''">
                                    <xsl:value-of select="lower-case($journal-title-en)" />
                                </xsl:when>
                                <xsl:otherwise>
                                    <xsl:value-of select="lower-case($journal-title-fallback)" />
                                </xsl:otherwise>
                            </xsl:choose>
                        </p>
                        <p class="journal-info-details">
                            <xsl:variable name="elocation-id" select="normalize-space(article-meta/elocation-id[1])" />
                            <xsl:variable name="page-count" select="normalize-space(article-meta/counts/page-count/@count)" />
                            <xsl:variable name="fpage" select="normalize-space(article-meta/fpage[1])" />
                            <xsl:variable name="lpage" select="normalize-space(article-meta/lpage[1])" />
                            <xsl:value-of select="$issue-year" />
                            <xsl:text>, vol. </xsl:text>
                            <xsl:value-of select="article-meta/volume" />
                            <xsl:text>, nº </xsl:text>
                            <xsl:value-of select="article-meta/issue" />
                            <span class="issue-title" />
                            <xsl:if test="$elocation-id != ''">
                                <xsl:text>, </xsl:text>
                                <xsl:value-of select="$elocation-id" />
                            </xsl:if>
                            <xsl:choose>
                                <xsl:when test="$page-count != ''">
                                    <xsl:text>, 1-</xsl:text>
                                    <xsl:value-of select="$page-count" />
                                </xsl:when>
                                <xsl:when test="$lpage != ''">
                                    <xsl:text>, 1-</xsl:text>
                                    <xsl:value-of select="$lpage" />
                                </xsl:when>
                                <xsl:when test="$fpage != ''">
                                    <xsl:text>, </xsl:text>
                                    <xsl:value-of select="$fpage" />
                                </xsl:when>
                            </xsl:choose>
                        </p>
                        <p class="journal-info-doi">
                            <xsl:variable name="doi"
                                select="normalize-space(article-meta/article-id[@pub-id-type='doi'][1])" />
                            <xsl:if test="$doi != ''">
                                <xsl:variable name="doi-url"
                                    select="if (starts-with($doi, 'http://') or starts-with($doi, 'https://')) then $doi else concat('https://doi.org/', $doi)" />
                                <a href="{$doi-url}"><xsl:value-of select="$doi-url" /></a>
                            </xsl:if>
                        </p>
                    </div>
                </div>

                <!-- Columna Centro -->
                <div class="header-center">
                    <p>Published by <xsl:value-of select="journal-meta/publisher/publisher-name" /></p>
                    <p>in <a href="https://revistas.um.es/analesps">https://revistas.um.es/analesps</a></p>
                    <xsl:choose>
                        <xsl:when test="article-meta/permissions/copyright-year">
                            <p>© Copyright <xsl:value-of
                                    select="article-meta/permissions/copyright-year" />: The
    author(s).</p>
                        </xsl:when>
                        <xsl:otherwise>
                            <p>© Copyright <xsl:value-of select="$issue-year" />:
    The author(s).</p>
                        </xsl:otherwise>
                    </xsl:choose>
                    <xsl:variable name="license-url" select="if (normalize-space(article-meta/permissions/license/@xlink:href) != '') then normalize-space(article-meta/permissions/license/@xlink:href) else 'https://creativecommons.org/licenses/by/4.0/'" />
                    <p>
                        <xsl:text>ISSN online: </xsl:text>
                        <xsl:value-of select="journal-meta/issn" />
                        <xsl:text>. License </xsl:text>
                        <a href="{$license-url}">Creative Commons 4.0 BY</a>
                    </p>
                </div>

                <!-- Columna Derecha -->
                <div class="header-right">
                    <span>Creative Commons</span>
                    <span>4.0: BY</span>
                    <img src="./ccby.png" alt="CC BY 4.0" class="cc-logo" />
                </div>
            </div>

            <!-- Título -->
            <div class="title-group">
                <h1>
                    <xsl:apply-templates select="article-meta/title-group/article-title/node()" />
                </h1>
                <xsl:if test="article-meta/title-group/subtitle">
                    <h2>
                        <xsl:apply-templates select="article-meta/title-group/subtitle/node()" />
                    </h2>
                </xsl:if>
            </div>

            <!-- Autores en Línea -->
            <xsl:variable name="all-affs" select="article-meta//aff" />
            <div class="analesps-authors-block">
                <xsl:for-each select="article-meta/contrib-group/contrib[@contrib-type='author']">
                    <div class="analesps-author">
                        <xsl:value-of select="name/given-names" />
                        <xsl:text> </xsl:text>
                        <xsl:value-of select="name/surname" />

                        <!-- Sup elements for affiliations -->
                        <xsl:variable name="valid-aff-xrefs" select="xref[@ref-type='aff'][@rid = $all-affs/@id]" />
                        <xsl:variable name="is-corresp" select="@corresp='yes' or exists(xref[@ref-type='corresp'])" />
                        <xsl:if test="$valid-aff-xrefs or $is-corresp">
                            <sup>
                                <xsl:for-each select="$valid-aff-xrefs">
                                    <xsl:variable name="target-aff" select="$all-affs[@id=current()/@rid][1]"/>
                                    <xsl:variable name="target-key" select="fj:aff-key($target-aff)"/>
                                    <xsl:for-each-group select="$all-affs" group-by="fj:aff-key(.)">
                                        <xsl:if test="current-grouping-key() = $target-key">
                                            <xsl:value-of select="position()"/>
                                        </xsl:if>
                                    </xsl:for-each-group>
                                    <xsl:if test="position() != last()">,</xsl:if>
                                </xsl:for-each>
                                <xsl:if test="$is-corresp">*</xsl:if>
                            </sup>
                        </xsl:if>
                    </div>
                    <xsl:if
                        test="position() != last()">
                        <xsl:choose>
                            <xsl:when test="position() = last() - 1"><xsl:text> and </xsl:text></xsl:when>
                            <xsl:otherwise>, </xsl:otherwise>
                        </xsl:choose>
                    </xsl:if>
                </xsl:for-each>
            </div>

            <!-- Filiaciones -->
            <div class="analesps-affiliations-block">
                <xsl:for-each-group select="$all-affs" group-by="fj:aff-key(.)">
                    <span class="analesps-affiliation">
                        <sup><xsl:value-of select="position()"/></sup>
                        <xsl:text> </xsl:text>
                        <xsl:value-of select="fj:aff-display-text(.)" />
                    </span>
                </xsl:for-each-group>
            </div>

            <!-- Resumen en 2 columnas -->
            <xsl:variable name="article-is-es"
                select="starts-with(lower-case(normalize-space(/article/@xml:lang)), 'es')" />
            <xsl:variable name="abstract-es" select="(
                article-meta/trans-abstract[@xml:lang='es'],
                if ($article-is-es) then article-meta/abstract else ()
            )[1]" />
            <xsl:variable name="abstract-en" select="(
                article-meta/trans-abstract[@xml:lang='en'],
                if (not($article-is-es)) then article-meta/abstract else ()
            )[1]" />
            <xsl:variable name="kwd-es" select="(
                article-meta/kwd-group[@xml:lang='es'],
                if ($article-is-es) then article-meta/kwd-group[not(@xml:lang)] else ()
            )[1]" />
            <xsl:variable name="kwd-en" select="(
                article-meta/kwd-group[@xml:lang='en'],
                if (not($article-is-es)) then article-meta/kwd-group[not(@xml:lang)] else ()
            )[1]" />
            <div class="analesps-abstracts-container">
                <div class="analesps-abstracts-grid">

                    <!-- Columna Izquierda: Español -->
                    <div class="analesps-abstract-col">
                        <!-- Título Español (cuando el artículo principal no es en español) -->
                        <xsl:if
                            test="not($article-is-es) and article-meta/title-group/trans-title-group[@xml:lang='es']/trans-title">
                            <p>
                                <span class="analesps-meta-label">Título: </span>
                                <xsl:apply-templates
                                    select="article-meta/title-group/trans-title-group[@xml:lang='es']/trans-title/node()" />
                            </p>
                        </xsl:if>

                        <!-- Abstract Español -->
                        <xsl:if test="$abstract-es">
                            <p>
                                <span class="analesps-meta-label">Resumen: </span>
                                <xsl:apply-templates
                                    select="$abstract-es/p/node() | $abstract-es/node()[not(self::p)]" />
                            </p>
                        </xsl:if>

                        <!-- Keywords Español -->
                        <xsl:if test="$kwd-es">
                            <p>
                                <span class="analesps-meta-label">Palabras clave: </span>
                                <xsl:for-each select="$kwd-es/kwd">
                                    <xsl:apply-templates select="node()" />
                                    <xsl:if test="not(ends-with(normalize-space(.), '.'))">
                                        <xsl:text>.</xsl:text>
                                    </xsl:if>
                                    <xsl:if test="position() != last()">
                                        <xsl:text> </xsl:text>
                                    </xsl:if>
                                </xsl:for-each>
                            </p>
                        </xsl:if>
                    </div>

                    <!-- Columna Derecha: Inglés -->
                    <div class="analesps-abstract-col">
                        <!-- Título Inglés (cuando el artículo principal es en español) -->
                        <xsl:if
                            test="$article-is-es and article-meta/title-group/trans-title-group[@xml:lang='en']/trans-title">
                            <p>
                                <span class="analesps-meta-label">Title: </span>
                                <xsl:apply-templates
                                    select="article-meta/title-group/trans-title-group[@xml:lang='en']/trans-title/node()" />
                            </p>
                        </xsl:if>

                        <!-- Abstract Inglés -->
                        <xsl:if test="$abstract-en">
                            <p>
                                <span class="analesps-meta-label">Abstract: </span>
                                <xsl:apply-templates
                                    select="$abstract-en/p/node() | $abstract-en/node()[not(self::p)]" />
                            </p>
                        </xsl:if>

                        <!-- Keywords Inglés -->
                        <xsl:if test="$kwd-en">
                            <p>
                                <span class="analesps-meta-label">Keywords: </span>
                                <xsl:for-each select="$kwd-en/kwd">
                                    <xsl:apply-templates select="node()" />
                                    <xsl:if test="not(ends-with(normalize-space(.), '.'))">
                                        <xsl:text>.</xsl:text>
                                    </xsl:if>
                                    <xsl:if test="position() != last()">
                                        <xsl:text> </xsl:text>
                                    </xsl:if>
                                </xsl:for-each>
                            </p>
                        </xsl:if>
                    </div>

                </div>
            </div>

            <!-- Caja Correspondencia y Fechas de historial -->
            <xsl:variable name="corresp-author"
                select="article-meta/contrib-group/contrib[@corresp='yes' or xref[@ref-type='corresp']]" />
            <xsl:variable name="history-dates" select="(
                article-meta/history/date[@date-type='received'][1],
                article-meta/history/date[@date-type='rev-recd'][1],
                article-meta/history/date[@date-type='accepted'][1]
            )" />
            <xsl:if test="$corresp-author or exists($history-dates)">
                <div class="analesps-corresp-box">
                    <xsl:if test="$corresp-author">
                        <p>
                            <span class="analesps-meta-label">* Correspondence address [Dirección para
    correspondencia]:</span>
                            <xsl:for-each select="$corresp-author">
                                <xsl:variable name="corresp-rid" select="xref[@ref-type='corresp'][1]/@rid" />
                                <xsl:variable name="corresp-node" select="if ($corresp-rid) then ancestor::article-meta/author-notes/corresp[@id = $corresp-rid][1] else ()" />
                                <br />
                                <xsl:choose>
                                    <xsl:when test="$corresp-node">
                                        <xsl:for-each select="$corresp-node/node()[not(self::label)]">
                                            <xsl:choose>
                                                <xsl:when test="self::email">
                                                    <a href="mailto:{normalize-space(.)}">
                                                        <xsl:value-of select="normalize-space(.)" />
                                                    </a>
                                                </xsl:when>
                                                <xsl:otherwise>
                                                    <xsl:value-of select="." />
                                                </xsl:otherwise>
                                            </xsl:choose>
                                        </xsl:for-each>
                                    </xsl:when>
                                    <xsl:otherwise>
                                        <xsl:value-of select="name/given-names" />
                                        <xsl:text> </xsl:text>
                                        <xsl:value-of select="name/surname" />
                                        <xsl:if test="email">
                                            <xsl:text>. E-mail: </xsl:text>
                                            <a href="mailto:{email}">
                                                <xsl:value-of select="email" />
                                            </a>
                                        </xsl:if>
                                        <xsl:text>.</xsl:text>
                                    </xsl:otherwise>
                                </xsl:choose>
                            </xsl:for-each>
                        </p>
                    </xsl:if>
                    <xsl:if test="exists($history-dates)">
                        <xsl:variable name="is-es" select="starts-with(lower-case(normalize-space(/article/@xml:lang)), 'es')" />
                        <p class="analesps-history-line">
                            <xsl:text>(</xsl:text>
                            <xsl:for-each select="$history-dates">
                                <xsl:choose>
                                    <xsl:when test="@date-type = 'received'">
                                        <xsl:value-of select="if ($is-es) then 'Artículo recibido: ' else 'Article received: '" />
                                    </xsl:when>
                                    <xsl:when test="@date-type = 'rev-recd'">
                                        <xsl:value-of select="if ($is-es) then 'revisado: ' else 'revised: '" />
                                    </xsl:when>
                                    <xsl:when test="@date-type = 'accepted'">
                                        <xsl:value-of select="if ($is-es) then 'aceptado: ' else 'accepted: '" />
                                    </xsl:when>
                                </xsl:choose>
                                <xsl:value-of select="day" />
                                <xsl:text>-</xsl:text>
                                <xsl:value-of select="month" />
                                <xsl:text>-</xsl:text>
                                <xsl:value-of select="year" />
                                <xsl:if test="position() != last()">
                                    <xsl:text>; </xsl:text>
                                </xsl:if>
                            </xsl:for-each>
                            <xsl:text>)</xsl:text>
                        </p>
                    </xsl:if>
                </div>
            </xsl:if>

        </header>
    </xsl:template>

</xsl:stylesheet>