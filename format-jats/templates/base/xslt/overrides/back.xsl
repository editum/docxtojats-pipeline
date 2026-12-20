<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="3.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">

    <xsl:template match="back">
        <footer class="back">
            <xsl:apply-templates select="*[not(local-name()='ref-list') and not(local-name()='app-group')]"/>
            
            <xsl:if test="//fn">
                <section class="notes">
                    <h2>
                        <xsl:choose>
                            <xsl:when test="/article/@xml:lang = 'es'">Notas</xsl:when>
                            <xsl:otherwise>Notes</xsl:otherwise>
                        </xsl:choose>
                    </h2>
                    <div class="notes-list">
                        <xsl:apply-templates select="//fn" mode="notes-section"/>
                    </div>
                </section>
            </xsl:if>

            <xsl:apply-templates select="ref-list"/>
            <xsl:apply-templates select="app-group"/>
        </footer>
    </xsl:template>

    <xsl:template match="app-group">
        <section class="appendices">
            <xsl:if test="@id">
                <xsl:attribute name="id"><xsl:value-of select="@id"/></xsl:attribute>
            </xsl:if>
            <xsl:if test="title">
                <h2 class="appendices-title">
                    <xsl:apply-templates select="title/node()"/>
                </h2>
            </xsl:if>
            <xsl:apply-templates select="*[not(self::title)]"/>
        </section>
    </xsl:template>

    <xsl:template match="app">
        <section class="appendix">
            <xsl:if test="@id">
                <xsl:attribute name="id"><xsl:value-of select="@id"/></xsl:attribute>
            </xsl:if>
            <xsl:choose>
                <xsl:when test="label and title">
                    <h2 class="appendix-heading">
                        <span class="appendix-label"><xsl:apply-templates select="label/node()"/></span>
                        <xsl:variable name="lbl" select="normalize-space(string(label))"/>
                        <xsl:if test="not(ends-with($lbl, '.') or ends-with($lbl, ':') or ends-with($lbl, '-') or ends-with($lbl, '&#x2013;') or ends-with($lbl, '&#x2014;'))">
                            <xsl:text>.</xsl:text>
                        </xsl:if>
                        <xsl:text> </xsl:text>
                        <span class="appendix-title"><xsl:apply-templates select="title/node()"/></span>
                    </h2>
                </xsl:when>
                <xsl:when test="label">
                    <h2 class="appendix-heading">
                        <span class="appendix-label"><xsl:apply-templates select="label/node()"/></span>
                    </h2>
                </xsl:when>
                <xsl:when test="title">
                    <h2 class="appendix-heading">
                        <span class="appendix-title"><xsl:apply-templates select="title/node()"/></span>
                    </h2>
                </xsl:when>
            </xsl:choose>
            <xsl:apply-templates select="*[not(self::label) and not(self::title)]"/>
        </section>
    </xsl:template>

    <xsl:template match="ack">
        <section class="acknowledgements">
            <h2>Acknowledgements</h2>
            <xsl:apply-templates/>
        </section>
    </xsl:template>

    <xsl:template match="fn-group">
        <!-- Ignorado porque las notas se extraen globalmente en la sección Notes -->
    </xsl:template>

    <xsl:template match="fn">
        <sup class="fn-link">
            <a href="#{@id}">
                <xsl:value-of select="label"/>
            </a>
        </sup>
    </xsl:template>

    <xsl:template match="fn" mode="notes-section">
        <div class="note" id="{@id}">
            <sup><xsl:value-of select="label"/></sup>
            <xsl:text> </xsl:text>
            <xsl:apply-templates select="*[not(self::label)]"/>
        </div>
    </xsl:template>

</xsl:stylesheet>
