<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="3.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:xlink="http://www.w3.org/1999/xlink">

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
            <div class="analesps-authors-block">
                <xsl:for-each select="article-meta/contrib-group/contrib[@contrib-type='author']">
                    <div class="analesps-author">
                        <xsl:value-of select="name/given-names" />
                        <xsl:text> </xsl:text>
                        <xsl:value-of select="name/surname" />

                        <!-- Sup elements for affiliations -->
                        <xsl:if test="xref[@ref-type='aff'] or @corresp='yes'">
                            <sup>
                                <xsl:for-each select="xref[@ref-type='aff']">
                                    <xsl:variable name="target-aff" select="//aff[@id=current()/@rid][1]"/>
                                    <xsl:variable name="target-key" select="concat(lower-case(normalize-space(($target-aff/institution[@content-type='original'][1], $target-aff/institution[1])[1])), '|', lower-case(normalize-space($target-aff/country[1])))"/>
                                    <xsl:for-each-group select="//aff" group-by="concat(lower-case(normalize-space((institution[@content-type='original'][1], institution[1])[1])), '|', lower-case(normalize-space(country[1])))">
                                        <xsl:if test="current-grouping-key() = $target-key">
                                            <xsl:value-of select="position()"/>
                                        </xsl:if>
                                    </xsl:for-each-group>
                                    <xsl:if test="position() != last()">,</xsl:if>
                                </xsl:for-each>
                                <xsl:if test="@corresp='yes'">*</xsl:if>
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
                <xsl:for-each-group select="article-meta/aff" group-by="concat(lower-case(normalize-space((institution[@content-type='original'][1], institution[1])[1])), '|', lower-case(normalize-space(country[1])))">
                    <xsl:variable name="structured-text" select="string-join((
                        institution[@content-type='orgdiv2'][normalize-space() != ''],
                        institution[@content-type='orgdiv1'][normalize-space() != ''],
                        institution[@content-type='orgname'][normalize-space() != ''],
                        addr-line/named-content[@content-type='city'][normalize-space() != ''],
                        addr-line/city[normalize-space() != ''],
                        addr-line/named-content[@content-type='state'][normalize-space() != ''],
                        addr-line/state[normalize-space() != '']
                    )/normalize-space(.), ', ')"/>
                    <xsl:variable name="base-text" select="if (institution[@content-type='original'][normalize-space() != '']) then normalize-space(institution[@content-type='original'][1]) else if ($structured-text != '') then $structured-text else normalize-space(institution[1])"/>
                    <xsl:variable name="country-text" select="normalize-space(country[1])"/>
                    <span class="analesps-affiliation">
                        <sup><xsl:value-of select="position()"/></sup>
                        <xsl:text> </xsl:text>
                        <xsl:value-of select="$base-text" />
                        <xsl:if test="$country-text != '' and not(ends-with(lower-case($base-text), lower-case($country-text)))">
                            <xsl:text>, </xsl:text>
                            <xsl:value-of select="$country-text" />
                        </xsl:if>
                    </span>
                </xsl:for-each-group>
            </div>

            <!-- Resumen en 2 columnas -->
            <div class="analesps-abstracts-container">
                <div class="analesps-abstracts-grid">

                    <!-- Columna Izquierda: Español -->
                    <div class="analesps-abstract-col">
                        <!-- Título Español -->
                        <xsl:if
                            test="article-meta/title-group/trans-title-group[@xml:lang='es']/trans-title">
                            <p>
                                <span class="analesps-meta-label">Título: </span>
                                <xsl:apply-templates
                                    select="article-meta/title-group/trans-title-group[@xml:lang='es']/trans-title/node()" />
                            </p>
                        </xsl:if>

                        <!-- Abstract Español -->
                        <xsl:if test="article-meta/trans-abstract[@xml:lang='es']">
                            <p>
                                <span class="analesps-meta-label">Resumen: </span>
                                <xsl:apply-templates
                                    select="article-meta/trans-abstract[@xml:lang='es']/p/node() | article-meta/trans-abstract[@xml:lang='es']/node()[not(self::p)]" />
                            </p>
                        </xsl:if>

                        <!-- Keywords Español -->
                        <xsl:if test="article-meta/kwd-group[@xml:lang='es']">
                            <p>
                                <span class="analesps-meta-label">Palabras clave: </span>
                                <xsl:for-each select="article-meta/kwd-group[@xml:lang='es']/kwd">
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
                        <!-- Abstract Inglés -->
                        <xsl:if test="article-meta/abstract">
                            <p>
                                <span class="analesps-meta-label">Abstract: </span>
                                <xsl:apply-templates
                                    select="article-meta/abstract/p/node() | article-meta/abstract/node()[not(self::p)]" />
                            </p>
                        </xsl:if>

                        <!-- Keywords Inglés -->
                        <xsl:if
                            test="article-meta/kwd-group[@xml:lang='en'] | article-meta/kwd-group[not(@xml:lang)]">
                            <p>
                                <span class="analesps-meta-label">Keywords: </span>
                                <xsl:for-each
                                    select="(article-meta/kwd-group[@xml:lang='en'] | article-meta/kwd-group[not(@xml:lang)])/kwd">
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
                select="article-meta/contrib-group/contrib[@corresp='yes']" />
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