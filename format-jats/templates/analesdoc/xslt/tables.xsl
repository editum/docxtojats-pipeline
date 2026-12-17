<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="3.0"
    xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:mml="http://www.w3.org/1998/Math/MathML"
    exclude-result-prefixes="mml">

    <!--
      Anales de Documentación:
      - Table content first (full 1px bordered grid via analesdoc/style/style.css)
      - Single inline italic <p class="table-caption"> below the table combining:
        Label (bold) + Title + Note prefix (bold) + Note + Source prefix (bold) + Source.
      - Excludes 1-row 2-cell MathML equation layout tables so base's disp-formula rule applies.
    -->
    <xsl:template
        match="table-wrap[not(not(label) and count(table/tbody/tr) = 1 and count(table/tbody/tr/td) = 2 and table/tbody/tr/td[1][.//mml:math] and matches(normalize-space(table/tbody/tr/td[2]), '^(\([A-Za-z0-9.\-]+\)|\[[A-Za-z0-9.\-]+\])$'))]">
        <section class="table-wrap">
            <xsl:if test="@id">
                <xsl:attribute name="id"><xsl:value-of select="@id" /></xsl:attribute>
            </xsl:if>

            <!-- Table content (supports single table or SciELO multi-table with panel-title rows) -->
            <xsl:for-each select="table">
                <xsl:variable name="panel-row" select="(thead/tr | tbody/tr | tr)[1][@content-type='panel-title']" />
                <xsl:if test="$panel-row">
                    <p class="table-panel-title">
                        <xsl:apply-templates select="($panel-row/th | $panel-row/td)[1]/node()" />
                    </p>
                </xsl:if>
                <div class="table-responsive">
                    <xsl:apply-templates select="." />
                </div>
            </xsl:for-each>

            <!-- Unified inline italic caption + note + source -->
            <xsl:call-template name="analesdoc-table-caption-line">
                <xsl:with-param name="label-node" select="label[1]" />
                <xsl:with-param name="title-node" select="caption/title[1]" />
                <xsl:with-param name="note-nodes" select="table-wrap-foot/p" />
                <xsl:with-param name="attrib-nodes" select="attrib | table-wrap-foot/attrib" />
            </xsl:call-template>
        </section>
    </xsl:template>

    <!-- Multi-panel table group (<table-wrap-group>) for Anales de Documentación -->
    <xsl:template match="table-wrap-group">
        <section class="table-wrap table-wrap-group">
            <xsl:if test="@id">
                <xsl:attribute name="id"><xsl:value-of select="@id" /></xsl:attribute>
            </xsl:if>

            <xsl:for-each select="table-wrap">
                <div class="table-panel">
                    <xsl:if test="@id">
                        <xsl:attribute name="id"><xsl:value-of select="@id" /></xsl:attribute>
                    </xsl:if>
                    <xsl:if test="label or caption/title">
                        <p class="table-panel-title">
                            <xsl:if test="label">
                                <xsl:value-of select="normalize-space(label)" />
                                <xsl:if test="caption/title">
                                    <xsl:text>. </xsl:text>
                                </xsl:if>
                            </xsl:if>
                            <xsl:if test="caption/title">
                                <xsl:apply-templates select="caption/title/node()" />
                            </xsl:if>
                        </p>
                    </xsl:if>
                    <xsl:for-each select="table">
                        <div class="table-responsive">
                            <xsl:apply-templates select="." />
                        </div>
                    </xsl:for-each>
                </div>
            </xsl:for-each>

            <!-- Unified inline italic caption + note + source (collecting child table-wrap notes/attribs) -->
            <xsl:call-template name="analesdoc-table-caption-line">
                <xsl:with-param name="label-node" select="label[1]" />
                <xsl:with-param name="title-node" select="caption/title[1]" />
                <xsl:with-param name="note-nodes" select="table-wrap-foot/p | table-wrap/table-wrap-foot/p" />
                <xsl:with-param name="attrib-nodes" select="attrib | table-wrap-foot/attrib | table-wrap/attrib | table-wrap/table-wrap-foot/attrib" />
            </xsl:call-template>
        </section>
    </xsl:template>

    <!-- Renders label, title, notes, and source attributions in a single inline italic paragraph with bold prefixes -->
    <xsl:template name="analesdoc-table-caption-line">
        <xsl:param name="label-node" />
        <xsl:param name="title-node" />
        <xsl:param name="note-nodes" />
        <xsl:param name="attrib-nodes" />

        <xsl:if test="$label-node or $title-node or $note-nodes or $attrib-nodes">
            <p class="table-caption">
                <!-- 1. Label prefix (bold), e.g. "Tabla III." or "Table II:" -->
                <xsl:if test="$label-node">
                    <xsl:variable name="raw-label" select="normalize-space($label-node)" />
                    <xsl:variable name="has-punct" select="matches($raw-label, '[.:]$')" />
                    <strong class="table-label">
                        <xsl:value-of select="$raw-label" />
                        <xsl:if test="not($has-punct) and ($title-node or $note-nodes or $attrib-nodes)">
                            <xsl:text>.</xsl:text>
                        </xsl:if>
                    </strong>
                    <xsl:if test="$title-node or $note-nodes or $attrib-nodes">
                        <xsl:text> </xsl:text>
                    </xsl:if>
                </xsl:if>

                <!-- 2. Title (italic via .table-caption, bolding any embedded Note/Source prefixes) -->
                <xsl:if test="$title-node">
                    <xsl:variable name="raw-title" select="normalize-space($title-node)" />
                    <xsl:variable name="clean-title" select="replace(replace($raw-title, '^\.\s*', ''), '\s+([.:,;])', '$1')" />
                    <xsl:analyze-string select="$clean-title" regex="(Notas?(?:\s+\d+)?[:.]|Notes?(?:\s+\d+)?[:.]|Fuentes?[:.]|Sources?[:.]|Fontes?[:.]|Quellen?[:.])" flags="i">
                        <xsl:matching-substring>
                            <strong><xsl:value-of select="." /></strong>
                        </xsl:matching-substring>
                        <xsl:non-matching-substring>
                            <xsl:value-of select="." />
                        </xsl:non-matching-substring>
                    </xsl:analyze-string>
                    <xsl:if test="$note-nodes or $attrib-nodes">
                        <xsl:if test="not(matches($clean-title, '[.!?]$'))">
                            <xsl:text>.</xsl:text>
                        </xsl:if>
                        <xsl:text> </xsl:text>
                    </xsl:if>
                </xsl:if>

                <!-- 3. Notes (inline, leading Note/Nota prefix bolded) -->
                <xsl:for-each select="$note-nodes">
                    <xsl:variable name="note-text" select="normalize-space(.)" />
                    <xsl:if test="$note-text != ''">
                        <span class="table-note-inline">
                            <xsl:call-template name="analesdoc-inline-prefixed-content">
                                <xsl:with-param name="node" select="." />
                            </xsl:call-template>
                        </span>
                        <xsl:if test="position() != last() or $attrib-nodes">
                            <xsl:if test="not(matches($note-text, '[.!?]$'))">
                                <xsl:text>.</xsl:text>
                            </xsl:if>
                            <xsl:text> </xsl:text>
                        </xsl:if>
                    </xsl:if>
                </xsl:for-each>

                <!-- 4. Source attribution (inline, leading Source/Fuente prefix bolded) -->
                <xsl:for-each select="$attrib-nodes">
                    <xsl:variable name="attrib-text" select="normalize-space(.)" />
                    <xsl:if test="$attrib-text != ''">
                        <span class="table-attrib-inline">
                            <xsl:call-template name="analesdoc-inline-prefixed-content">
                                <xsl:with-param name="node" select="." />
                            </xsl:call-template>
                        </span>
                        <xsl:if test="position() != last()">
                            <xsl:if test="not(matches($attrib-text, '[.!?]$'))">
                                <xsl:text>.</xsl:text>
                            </xsl:if>
                            <xsl:text> </xsl:text>
                        </xsl:if>
                    </xsl:if>
                </xsl:for-each>
            </p>
        </xsl:if>
    </xsl:template>

    <!-- Preserves inline markup inside a note/attrib node while ensuring its leading prefix (Nota./Note./Fuente:/Source:) is bold -->
    <xsl:template name="analesdoc-inline-prefixed-content">
        <xsl:param name="node" />
        <xsl:variable name="significant" select="$node/node()[not(self::text() and normalize-space(.) = '')]" />
        <xsl:variable name="first" select="$significant[1]" />
        <xsl:variable name="prefix-re" select="'^(Notas?|Notes?|Subt[ií]tulos?|Subtitles?|Fuentes?|Sources?|Fontes?|Quellen?)(\s+(?:\d+|[a-zA-Z*]{1,3}))?\s*[:.,;—–-]?$'" />

        <xsl:choose>
            <!-- First child is an inline element like <bold>Fuente:</bold> or <italic>Nota.</italic> -->
            <xsl:when test="$first[self::bold or self::italic] and matches(normalize-space($first), $prefix-re, 'i')">
                <strong><xsl:value-of select="normalize-space($first)" /></strong>
                <xsl:variable name="rest" select="$first/following-sibling::node()" />
                <xsl:if test="$rest[1][self::text()] and not(matches($rest[1], '^[\s.:,;—–-]'))">
                    <xsl:text> </xsl:text>
                </xsl:if>
                <xsl:apply-templates select="$rest" />
            </xsl:when>

            <!-- First child is a text node starting with a Note/Source prefix -->
            <xsl:when test="$first[self::text()]">
                <xsl:analyze-string select="$first" regex="^(\s*)((?:Notas?|Notes?|Subt[ií]tulos?|Subtitles?|Fuentes?|Sources?|Fontes?|Quellen?)(?:\s+(?:\d+|[a-zA-Z*]{1,3}))?\s*[:.,;—–-])([\s\S]*)$" flags="i">
                    <xsl:matching-substring>
                        <strong><xsl:value-of select="regex-group(2)" /></strong>
                        <xsl:value-of select="regex-group(3)" />
                    </xsl:matching-substring>
                    <xsl:non-matching-substring>
                        <xsl:value-of select="." />
                    </xsl:non-matching-substring>
                </xsl:analyze-string>
                <xsl:apply-templates select="$first/following-sibling::node()" />
            </xsl:when>

            <!-- Fallback: render children directly -->
            <xsl:otherwise>
                <xsl:apply-templates select="$node/node()" />
            </xsl:otherwise>
        </xsl:choose>
    </xsl:template>

</xsl:stylesheet>
