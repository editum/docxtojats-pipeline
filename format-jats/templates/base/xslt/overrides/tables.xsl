<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="3.0"
    xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:mml="http://www.w3.org/1998/Math/MathML"
    exclude-result-prefixes="mml">

    <!-- Convert legacy 1-row 2-cell equation layout tables into semantic disp-formula -->
    <xsl:template
        match="table-wrap[not(label) and count(table/tbody/tr) = 1 and count(table/tbody/tr/td) = 2 and table/tbody/tr/td[1][.//mml:math] and matches(normalize-space(table/tbody/tr/td[2]), '^(\([A-Za-z0-9.\-]+\)|\[[A-Za-z0-9.\-]+\])$')]">
        <disp-formula>
            <xsl:if test="@id">
                <xsl:attribute name="id"><xsl:value-of select="@id" /></xsl:attribute>
            </xsl:if>
            <span class="formula-body">
                <xsl:for-each
                    select="table/tbody/tr/td[1]/node()[not(self::p[table-wrap and normalize-space(table-wrap/table) = ''])]">
                    <xsl:choose>
                        <xsl:when test="self::disp-formula">
                            <xsl:apply-templates select="node()[not(self::label)]" />
                        </xsl:when>
                        <xsl:otherwise>
                            <xsl:apply-templates select="." />
                        </xsl:otherwise>
                    </xsl:choose>
                </xsl:for-each>
            </span>
            <span class="formula-label">
                <xsl:value-of select="normalize-space(table/tbody/tr/td[2])" />
            </span>
        </disp-formula>
    </xsl:template>

    <xsl:template
        match="table-wrap">
        <section class="table-wrap">
            <xsl:if test="@id">
                <xsl:attribute name="id"><xsl:value-of select="@id" /></xsl:attribute>
            </xsl:if>

            <!-- APA: Label on its own line, bold -->
            <xsl:if test="label">
                <p class="table-label">
                    <strong>
                        <xsl:value-of select="label" />
                    </strong>
                </p>
            </xsl:if>

            <!-- APA: Caption title on next line, italic, strip leading dot/space -->
            <xsl:if test="caption/title">
                <p class="table-caption">
                    <em>
                        <xsl:variable name="raw-title" select="normalize-space(caption/title)" />
                        <xsl:choose>
                            <xsl:when test="starts-with($raw-title, '. ')">
                                <xsl:value-of select="substring($raw-title, 3)" />
                            </xsl:when>
                            <xsl:when test="starts-with($raw-title, '.')">
                                <xsl:value-of select="substring($raw-title, 2)" />
                            </xsl:when>
                            <xsl:otherwise>
                                <xsl:value-of select="$raw-title" />
                            </xsl:otherwise>
                        </xsl:choose>
                    </em>
                </p>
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

            <!-- APA: Only show table-wrap-foot for Notes, not repeat label/caption -->
            <xsl:if test="table-wrap-foot">
                <div class="table-foot">
                    <xsl:apply-templates select="table-wrap-foot" />
                </div>
            </xsl:if>

            <!-- Source attribution -->
            <xsl:if test="attrib">
                <div class="table-attrib">
                    <xsl:apply-templates select="attrib" />
                </div>
            </xsl:if>
        </section>
    </xsl:template>

    <!-- Multi-panel table group (<table-wrap-group>) -->
    <xsl:template match="table-wrap-group">
        <section class="table-wrap table-wrap-group">
            <xsl:if test="@id">
                <xsl:attribute name="id"><xsl:value-of select="@id" /></xsl:attribute>
            </xsl:if>

            <xsl:if test="label">
                <p class="table-label">
                    <strong>
                        <xsl:value-of select="label" />
                    </strong>
                </p>
            </xsl:if>

            <xsl:if test="caption/title">
                <p class="table-caption">
                    <em>
                        <xsl:variable name="raw-title" select="normalize-space(caption/title)" />
                        <xsl:choose>
                            <xsl:when test="starts-with($raw-title, '. ')">
                                <xsl:value-of select="substring($raw-title, 3)" />
                            </xsl:when>
                            <xsl:when test="starts-with($raw-title, '.')">
                                <xsl:value-of select="substring($raw-title, 2)" />
                            </xsl:when>
                            <xsl:otherwise>
                                <xsl:value-of select="$raw-title" />
                            </xsl:otherwise>
                        </xsl:choose>
                    </em>
                </p>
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
                    <xsl:if test="table-wrap-foot">
                        <div class="table-foot">
                            <xsl:apply-templates select="table-wrap-foot" />
                        </div>
                    </xsl:if>
                    <xsl:if test="attrib">
                        <div class="table-attrib">
                            <xsl:apply-templates select="attrib" />
                        </div>
                    </xsl:if>
                </div>
            </xsl:for-each>

            <xsl:if test="table-wrap-foot">
                <div class="table-foot">
                    <xsl:apply-templates select="table-wrap-foot" />
                </div>
            </xsl:if>

            <xsl:if test="attrib">
                <div class="table-attrib">
                    <xsl:apply-templates select="attrib" />
                </div>
            </xsl:if>
        </section>
    </xsl:template>

    <!-- Suppress panel-title rows inside <table> since they are rendered above as .table-panel-title -->
    <xsl:template match="tr[@content-type='panel-title']" />

    <xsl:template
        match="table-wrap-foot">
        <xsl:apply-templates />
    </xsl:template>

    <xsl:template match="table">
        <table>
            <xsl:apply-templates />
        </table>
    </xsl:template>

    <xsl:template
        match="thead | tbody | tr | td | th">
        <xsl:copy>
            <xsl:copy-of select="@*" />
            <xsl:apply-templates />
        </xsl:copy>
    </xsl:template>

</xsl:stylesheet>