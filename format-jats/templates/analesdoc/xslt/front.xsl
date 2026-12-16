<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="3.0"
    xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:xlink="http://www.w3.org/1999/xlink"
    xmlns:xs="http://www.w3.org/2001/XMLSchema"
    xmlns:fj="http://format-jats.local/ns"
    exclude-result-prefixes="xs fj xlink">

    <xsl:template match="front">
        <header class="front">
            <!-- Inject dynamic PDF metadata block -->
            <xsl:call-template name="analesdoc-calculated-vars"/>

            <xsl:apply-templates select="article-meta"/>
        </header>
    </xsl:template>

    <xsl:template match="article-meta">
        <xsl:variable name="issue-year" select="normalize-space((
            pub-date[@date-type='collection' or @pub-type='collection']/year,
            pub-date[@date-type='pub' or @pub-type='epub']/year,
            pub-date/year
        )[1])"/>
        <xsl:variable name="lang-norm" select="lower-case(normalize-space($main-lang))"/>
        <xsl:variable name="is-es" select="starts-with($lang-norm, 'es')"/>
        <xsl:variable name="is-en" select="starts-with($lang-norm, 'en')"/>

        <div class="article-meta">
            <!-- 1. Issue Cover Logo (populated via XML self-uri or config.issue_cover) -->
            <xsl:choose>
                <xsl:when test="self-uri[@specific-use='issue-cover']">
                    <div class="issue-cover">
                        <img src="{normalize-space(self-uri[@specific-use='issue-cover'][1]/@xlink:href)}" alt="Issue Cover"/>
                    </div>
                </xsl:when>
                <xsl:otherwise>
                    <div class="issue-cover"></div>
                </xsl:otherwise>
            </xsl:choose>

            <!-- 2. Main Title -->
            <div class="title-group">
                <h1><xsl:apply-templates select="title-group/article-title/node()"/></h1>
                <xsl:if test="title-group/subtitle">
                    <h2><xsl:apply-templates select="title-group/subtitle/node()"/></h2>
                </xsl:if>
            </div>

            <!-- 3. Authors with inline affiliation & ORCID underneath each author -->
            <xsl:variable name="all-affs" select=".//aff"/>
            <div class="contrib-group">
                <xsl:for-each select="contrib-group/contrib[@contrib-type='author']">
                    <div class="contrib">
                        <div class="author-line">
                            <xsl:choose>
                                <xsl:when test="email">
                                    <a href="mailto:{normalize-space(email)}" class="author-email-link">
                                        <span class="author-name">
                                            <xsl:value-of select="name/given-names"/>
                                            <xsl:text> </xsl:text>
                                            <xsl:value-of select="name/surname"/>
                                        </span>
                                    </a>
                                </xsl:when>
                                <xsl:otherwise>
                                    <span class="author-name">
                                        <xsl:value-of select="name/given-names"/>
                                        <xsl:text> </xsl:text>
                                        <xsl:value-of select="name/surname"/>
                                    </span>
                                </xsl:otherwise>
                            </xsl:choose>
                        </div>

                        <!-- Author affiliations directly under the author name -->
                        <xsl:variable name="valid-aff-xrefs" select="xref[@ref-type='aff'][@rid = $all-affs/@id]"/>
                        <xsl:for-each select="$valid-aff-xrefs">
                            <xsl:variable name="target-aff" select="$all-affs[@id = current()/@rid][1]"/>
                            <xsl:variable name="aff-text" select="fj:aff-display-text($target-aff)"/>
                            <xsl:if test="$aff-text != ''">
                                <div class="author-affiliation">
                                    <xsl:value-of select="$aff-text"/>
                                    <xsl:if test="not(ends-with($aff-text, '.'))">
                                        <xsl:text>.</xsl:text>
                                    </xsl:if>
                                </div>
                            </xsl:if>
                        </xsl:for-each>
                        <xsl:for-each select="aff">
                            <xsl:variable name="aff-text" select="fj:aff-display-text(.)"/>
                            <xsl:if test="$aff-text != ''">
                                <div class="author-affiliation">
                                    <xsl:value-of select="$aff-text"/>
                                    <xsl:if test="not(ends-with($aff-text, '.'))">
                                        <xsl:text>.</xsl:text>
                                    </xsl:if>
                                </div>
                            </xsl:if>
                        </xsl:for-each>

                        <!-- ORCID link (plain blue underlined URL, no icon) -->
                        <xsl:for-each select="contrib-id[@contrib-id-type='orcid'][normalize-space(.) != '']">
                            <xsl:variable name="orcid-raw" select="normalize-space(.)"/>
                            <xsl:variable name="orcid-url" select="if (starts-with($orcid-raw, 'http://') or starts-with($orcid-raw, 'https://')) then $orcid-raw else concat('https://orcid.org/', $orcid-raw)"/>
                            <div class="orcid">
                                <a href="{$orcid-url}" target="_blank" rel="noopener noreferrer">
                                    <xsl:value-of select="$orcid-url"/>
                                </a>
                            </div>
                        </xsl:for-each>
                    </div>
                </xsl:for-each>
            </div>

            <!-- Fallback for unreferenced affiliations -->
            <xsl:variable name="referenced-aff-ids" select="contrib-group/contrib[@contrib-type='author']/xref[@ref-type='aff']/@rid"/>
            <xsl:variable name="orphan-affs" select="$all-affs[not(parent::contrib) and not(@id = $referenced-aff-ids)]"/>
            <xsl:if test="$orphan-affs">
                <div class="affiliations-list">
                    <xsl:for-each-group select="$orphan-affs" group-by="fj:aff-key(.)">
                        <xsl:variable name="aff-text" select="fj:aff-display-text(.)"/>
                        <xsl:if test="$aff-text != ''">
                            <div class="author-affiliation">
                                <xsl:value-of select="$aff-text"/>
                                <xsl:if test="not(ends-with($aff-text, '.'))">
                                    <xsl:text>.</xsl:text>
                                </xsl:if>
                            </div>
                        </xsl:if>
                    </xsl:for-each-group>
                </div>
            </xsl:if>

            <!-- 4. Metadata Block (indented abstracts, keywords, copyright, history) -->
            <div class="analesdoc-meta">
                <!-- 4.1 Main Abstract & Keywords -->
                <div class="meta-block" lang="{$main-lang}">
                    <xsl:if test="abstract">
                        <p>
                            <span class="meta-label">
                                <xsl:call-template name="get-label">
                                    <xsl:with-param name="lang" select="$main-lang"/>
                                    <xsl:with-param name="type" select="'Abstract'"/>
                                </xsl:call-template>
                                <xsl:text>: </xsl:text>
                            </span>
                            <xsl:apply-templates select="abstract/p/node() | abstract/node()[not(self::p)]"/>
                        </p>
                    </xsl:if>

                    <xsl:variable name="main-kwd" select="(kwd-group[@xml:lang=$main-lang], kwd-group[not(@xml:lang)])[1]"/>
                    <xsl:if test="$main-kwd/kwd">
                        <p>
                            <span class="meta-label">
                                <xsl:call-template name="get-label">
                                    <xsl:with-param name="lang" select="$main-lang"/>
                                    <xsl:with-param name="type" select="'Keywords'"/>
                                </xsl:call-template>
                                <xsl:text>: </xsl:text>
                            </span>
                            <xsl:for-each select="$main-kwd/kwd">
                                <xsl:apply-templates select="node()"/>
                                <xsl:if test="position() != last()">; </xsl:if>
                            </xsl:for-each>
                            <xsl:text>.</xsl:text>
                        </p>
                    </xsl:if>
                </div>

                <!-- 4.2 Secondary Language Block (en for es articles; es for en articles; es+en for other languages) -->
                <xsl:variable name="meta" select="."/>
                <xsl:variable name="secondary-langs" as="xs:string*" select="
                    if ($is-es) then ('en')
                    else if ($is-en) then ('es')
                    else ('es', 'en')
                "/>
                <xsl:for-each select="$secondary-langs">
                    <xsl:variable name="lang" select="."/>
                    <xsl:variable name="has-title" select="exists($meta/title-group/trans-title-group[@xml:lang=$lang]/trans-title[normalize-space() != ''])"/>
                    <xsl:variable name="has-abs" select="exists($meta/trans-abstract[@xml:lang=$lang][normalize-space() != ''])"/>
                    <xsl:variable name="has-kwd" select="exists($meta/kwd-group[@xml:lang=$lang]/kwd)"/>
                    <xsl:if test="$has-title or $has-abs or $has-kwd">
                        <div class="meta-block" lang="{$lang}">
                            <xsl:if test="$has-title">
                                <xsl:variable name="t-text" select="normalize-space($meta/title-group/trans-title-group[@xml:lang=$lang]/trans-title[1])"/>
                                <p>
                                    <span class="meta-label">
                                        <xsl:call-template name="get-label">
                                            <xsl:with-param name="lang" select="$lang"/>
                                            <xsl:with-param name="type" select="'Title'"/>
                                        </xsl:call-template>
                                        <xsl:text>: </xsl:text>
                                    </span>
                                    <span class="trans-title">
                                        <xsl:apply-templates select="$meta/title-group/trans-title-group[@xml:lang=$lang]/trans-title[1]/node()"/>
                                        <xsl:if test="not(ends-with($t-text, '.') or ends-with($t-text, '?') or ends-with($t-text, '!'))">
                                            <xsl:text>.</xsl:text>
                                        </xsl:if>
                                    </span>
                                </p>
                            </xsl:if>

                            <xsl:if test="$has-abs">
                                <p>
                                    <span class="meta-label">
                                        <xsl:call-template name="get-label">
                                            <xsl:with-param name="lang" select="$lang"/>
                                            <xsl:with-param name="type" select="'Abstract'"/>
                                        </xsl:call-template>
                                        <xsl:text>: </xsl:text>
                                    </span>
                                    <xsl:apply-templates select="$meta/trans-abstract[@xml:lang=$lang][1]/p/node() | $meta/trans-abstract[@xml:lang=$lang][1]/node()[not(self::p)]"/>
                                </p>
                            </xsl:if>

                            <xsl:if test="$has-kwd">
                                <p>
                                    <span class="meta-label">
                                        <xsl:call-template name="get-label">
                                            <xsl:with-param name="lang" select="$lang"/>
                                            <xsl:with-param name="type" select="'Keywords'"/>
                                        </xsl:call-template>
                                        <xsl:text>: </xsl:text>
                                    </span>
                                    <xsl:for-each select="$meta/kwd-group[@xml:lang=$lang][1]/kwd">
                                        <xsl:apply-templates select="node()"/>
                                        <xsl:if test="position() != last()">; </xsl:if>
                                    </xsl:for-each>
                                    <xsl:text>.</xsl:text>
                                </p>
                            </xsl:if>
                        </div>
                    </xsl:if>
                </xsl:for-each>

                <!-- 4.3 Copyright -->
                <xsl:variable name="copyright-year" select="if (normalize-space(permissions/copyright-year[1]) != '') then normalize-space(permissions/copyright-year[1]) else $issue-year"/>
                <xsl:variable name="license-url" select="if (normalize-space(permissions/license[1]/@xlink:href) != '') then normalize-space(permissions/license[1]/@xlink:href) else 'https://creativecommons.org/licenses/by/4.0/'"/>
                <div class="copyright-block">
                    <p>
                        <span class="meta-label">Copyright: </span>
                        <xsl:choose>
                            <xsl:when test="permissions/copyright-statement[normalize-space() != '']">
                                <xsl:apply-templates select="permissions/copyright-statement[1]/node()"/>
                            </xsl:when>
                            <xsl:when test="$is-en">
                                <xsl:text>© </xsl:text>
                                <xsl:value-of select="$copyright-year"/>
                                <xsl:text> Servicio de Publicaciones de la Universidad de Murcia (Spain). This is an open-access article distributed under the terms of the Creative Commons Attribution 4.0 International License (</xsl:text>
                                <a href="{$license-url}" target="_blank" rel="noopener noreferrer">CC BY 4.0</a>
                                <xsl:text>).</xsl:text>
                            </xsl:when>
                            <xsl:otherwise>
                                <xsl:text>© </xsl:text>
                                <xsl:value-of select="$copyright-year"/>
                                <xsl:text> Servicio de Publicaciones de la Universidad de Murcia (Spain). Este es un artículo de acceso abierto distribuido bajo los términos de la licencia Creative Commons Reconocimiento 4.0 Internacional (</xsl:text>
                                <a href="{$license-url}" target="_blank" rel="noopener noreferrer">CC BY 4.0</a>
                                <xsl:text>).</xsl:text>
                            </xsl:otherwise>
                        </xsl:choose>
                    </p>
                </div>

                <!-- 4.4 History / Datos de edición -->
                <xsl:if test="history/date">
                    <div class="history-block">
                        <p>
                            <span class="meta-label">
                                <xsl:choose>
                                    <xsl:when test="$is-en">Publication history: </xsl:when>
                                    <xsl:otherwise>Datos de edición: </xsl:otherwise>
                                </xsl:choose>
                            </span>
                            <xsl:for-each select="history/date">
                                <xsl:choose>
                                    <xsl:when test="@date-type = 'received'">
                                        <xsl:value-of select="if ($is-en) then 'Received' else 'Recibido'"/>
                                    </xsl:when>
                                    <xsl:when test="@date-type = 'rev-recd'">
                                        <xsl:value-of select="if ($is-en) then 'Revised' else 'Revisado'"/>
                                    </xsl:when>
                                    <xsl:when test="@date-type = 'accepted'">
                                        <xsl:value-of select="if ($is-en) then 'Accepted' else 'Aceptado'"/>
                                    </xsl:when>
                                    <xsl:when test="@date-type = 'pub'">
                                        <xsl:value-of select="if ($is-en) then 'Published' else 'Publicado'"/>
                                    </xsl:when>
                                    <xsl:otherwise><xsl:value-of select="@date-type"/></xsl:otherwise>
                                </xsl:choose>
                                <xsl:text>: </xsl:text>
                                <xsl:value-of select="day"/>
                                <xsl:text>-</xsl:text>
                                <xsl:value-of select="month"/>
                                <xsl:text>-</xsl:text>
                                <xsl:value-of select="year"/>
                                <xsl:if test="position() != last()">; </xsl:if>
                            </xsl:for-each>
                            <xsl:text>.</xsl:text>
                        </p>
                    </div>
                </xsl:if>
            </div>
        </div>
    </xsl:template>

    <!-- Dynamic Calculated PDF Variables (language-aware author conjunction + issue-cover + pub-year + doi-link) -->
    <xsl:template name="analesdoc-calculated-vars">
        <xsl:variable name="lang-norm" select="lower-case(normalize-space(/article/@xml:lang))"/>
        <xsl:variable name="conj" select="
            if (starts-with($lang-norm, 'es')) then ' y '
            else if (starts-with($lang-norm, 'pt')) then ' e '
            else if (starts-with($lang-norm, 'fr')) then ' et '
            else ' and '
        "/>
        <div id="pdf-calculated-vars" style="display: none;">
            <!-- #one-line-authors# -->
            <div data-var="one-line-authors">
                <xsl:variable name="authors" select="//contrib[@contrib-type='author']"/>
                <xsl:for-each select="$authors">
                    <xsl:value-of select="name/given-names"/>
                    <xsl:text> </xsl:text>
                    <xsl:value-of select="name/surname"/>
                    <xsl:choose>
                        <xsl:when test="position() = last()"/>
                        <xsl:when test="position() = last() - 1">
                            <xsl:value-of select="$conj"/>
                        </xsl:when>
                        <xsl:otherwise>, </xsl:otherwise>
                    </xsl:choose>
                </xsl:for-each>
            </div>
            <!-- #one-line-authors-compact# -->
            <div data-var="one-line-authors-compact">
                <xsl:variable name="authors" select="//contrib[@contrib-type='author']"/>
                <xsl:choose>
                    <xsl:when test="count($authors) &gt; 2">
                        <xsl:value-of select="$authors[1]/name/given-names"/>
                        <xsl:text> </xsl:text>
                        <xsl:value-of select="$authors[1]/name/surname"/>
                        <xsl:text> et al.</xsl:text>
                    </xsl:when>
                    <xsl:when test="count($authors) = 2">
                        <xsl:value-of select="$authors[1]/name/given-names"/>
                        <xsl:text> </xsl:text>
                        <xsl:value-of select="$authors[1]/name/surname"/>
                        <xsl:value-of select="$conj"/>
                        <xsl:value-of select="$authors[2]/name/given-names"/>
                        <xsl:text> </xsl:text>
                        <xsl:value-of select="$authors[2]/name/surname"/>
                    </xsl:when>
                    <xsl:when test="count($authors) = 1">
                        <xsl:value-of select="$authors[1]/name/given-names"/>
                        <xsl:text> </xsl:text>
                        <xsl:value-of select="$authors[1]/name/surname"/>
                    </xsl:when>
                </xsl:choose>
            </div>
            <!-- #issue-cover# -->
            <div data-var="issue-cover">
                <xsl:value-of select="normalize-space(article-meta/self-uri[@specific-use='issue-cover'][1]/@xlink:href)"/>
            </div>
            <!-- #pub-year# -->
            <div data-var="pub-year">
                <xsl:value-of select="normalize-space((
                    article-meta/pub-date[@date-type='collection' or @pub-type='collection']/year,
                    article-meta/pub-date[@date-type='pub' or @pub-type='epub']/year,
                    article-meta/pub-date/year
                )[1])"/>
            </div>
            <!-- #doi-link# -->
            <div data-var="doi-link">
                <xsl:variable name="doi" select="normalize-space(article-meta/article-id[@pub-id-type='doi'][1])"/>
                <xsl:if test="$doi != ''">
                    <xsl:variable name="doi-url" select="if (starts-with($doi, 'http://') or starts-with($doi, 'https://')) then $doi else concat('https://doi.org/', $doi)"/>
                    <a href="{$doi-url}"><xsl:value-of select="$doi-url"/></a>
                </xsl:if>
            </div>
        </div>
    </xsl:template>

</xsl:stylesheet>
